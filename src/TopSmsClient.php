<?php

declare(strict_types=1);

namespace TopSms;

/**
 * Oficiální PHP klient pro REST API SMS brány TopSMS (topsms.eu / topsms.cz).
 *
 * Dokumentace: https://www.topsms.cz/api-integrace/rest-api (česky), https://topsms.eu/docs (English)
 *
 * ```php
 * $client = new \TopSms\TopSmsClient('CLIENT_ID', 'SECRET');
 * $result = $client->send('+420601234567', 'Vase objednavka je na ceste.', 'MojeFirma');
 * echo $result['id']; // interní ID pro dotaz na stav
 * ```
 */
class TopSmsClient
{
    public const VERSION = '1.3.0';

    /** @var string */
    private $clientId;

    /** @var string */
    private $secret;

    /** @var string */
    private $baseUrl;

    /** @var int */
    private $timeoutSeconds;

    public function __construct(
        string $clientId,
        string $secret,
        string $baseUrl = 'https://www.topsms.cz',
        int $timeoutSeconds = 15
    ) {
        $this->clientId = $clientId;
        $this->secret = $secret;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeoutSeconds = $timeoutSeconds;
    }

    /**
     * Odešle SMS. Kredit se odečte okamžitě, cena je v odpovědi.
     *
     * @param string      $to   Číslo v mezinárodním formátu (+420601234567)
     * @param string      $text Text zprávy (GSM-7: 160 znaků / Unicode: 70 znaků na segment)
     * @param string|null $from Jméno odesílatele (schválené Sender ID), výchozí "TopSMS"
     * @param array<string,mixed> $options Volitelně: send_at (ISO 8601 nebo \DateTimeInterface = plánované odeslání),
     *                                     smart_encoding (bool), ignore_optout (bool), idempotency_key (string:
     *                                     opakovaný požadavek se stejným klíčem do 24 h zprávu znovu nepošle),
     *                                     quiet_hours (true = 20:00-08:00, nebo "21:00-07:30": v nočním klidu se
     *                                     zpráva naplánuje na jeho konec), dry_run (true = jen odhad, viz estimate())
     *
     * @return array<string,mixed> ok, id, externalId, to, from, smsCount, price, status; u send_at navíc scheduled, jobId, sendAt
     *
     * @throws TopSmsException při chybě (402 = nedostatečný kredit, 400 = neplatné číslo…)
     */
    public function send(string $to, string $text, ?string $from = null, array $options = []): array
    {
        $payload = ['to' => $to, 'text' => $text];
        if ($from !== null) {
            $payload['from'] = $from;
        }

        return $this->request('POST', '/api/sms/send', $payload + self::bodyOptions($options), self::idempotencyKey($options));
    }

    /**
     * Odhad bez odeslání: počet segmentů, kódování a cena. Nic se neodešle ani neúčtuje.
     *
     * @return array<string,mixed> ok, dry_run, to, smsCount, encoding, characters, perSegment, price, sufficientCredit
     */
    public function estimate(string $to, string $text): array
    {
        return $this->request('POST', '/api/sms/send', ['to' => $to, 'text' => $text, 'dry_run' => true]);
    }

    /**
     * Hromadné odeslání, až 500 příjemců jedním požadavkem (POST /api/sms/send-bulk).
     * Dávka nad 50 příjemců (nebo s volbou async) jde do fronty: odpověď obsahuje jobId, stav vrací job().
     *
     * @param string[]|array<int,array<string,mixed>> $recipients Čísla pro společný text, nebo pole
     *                                     ['to' => ..., 'text' => ...] s vlastním textem pro každého příjemce, nebo
     *                                     ['to' => ..., 'variables' => ['jmeno' => 'Petr']] se společným textem $text
     * @param string|null $text Společný text; s proměnnými {jmeno} se doplní z 'variables' každého příjemce.
     *                          Když některému příjemci proměnná chybí, API vrátí 400 missing_variable a nic neodejde.
     * @param array<string,mixed> $options Stejné jako u send(), navíc async (bool)
     *
     * @return array<string,mixed> ok, total, accepted, rejected, price, results; ve frontě navíc queued, jobId, statusUrl
     */
    public function sendBulk(array $recipients, ?string $text = null, ?string $from = null, array $options = []): array
    {
        $first = reset($recipients);
        if (is_array($first)) {
            $payload = ['messages' => array_values($recipients)];
            if ($text !== null) {
                $payload['text'] = $text;
            }
        } else {
            $payload = ['to' => array_values($recipients), 'text' => (string) $text];
        }
        if ($from !== null) {
            $payload['from'] = $from;
        }
        if (!empty($options['async'])) {
            $payload['async'] = true;
        }

        return $this->request('POST', '/api/sms/send-bulk', $payload + self::bodyOptions($options), self::idempotencyKey($options));
    }

    /**
     * Kontrola čísel před odesláním (POST /api/lookup), zdarma, až 100 čísel: platnost, země, typ čísla, cena za segment
     * pro váš účet a zda je číslo odhlášené. Kontroluje tvar a číselnou řadu, neověřuje, jestli je číslo právě aktivní.
     *
     * @param string|string[] $numbers
     *
     * @return array<string,mixed> ok, currency, results[]: input, valid, sendable, reason, hint, number, country, type,
     *                             pricePerSegment, optedOut
     */
    public function lookup($numbers): array
    {
        return $this->request('POST', '/api/lookup', ['numbers' => array_values((array) $numbers)]);
    }

    /**
     * Stav dávky z fronty nebo plánovaného odeslání (GET /api/sms/jobs/{id}).
     *
     * @return array<string,mixed>
     */
    public function job(string $jobId): array
    {
        return $this->request('GET', '/api/sms/jobs/' . rawurlencode($jobId));
    }

    /**
     * Zrušení plánovaného odeslání nebo dávky, která se ještě neodesílá (DELETE /api/sms/jobs/{id}). Kredit se vrátí.
     *
     * @return array<string,mixed>
     */
    public function cancelJob(string $jobId): array
    {
        return $this->request('DELETE', '/api/sms/jobs/' . rawurlencode($jobId));
    }

    /**
     * Odeslání ověřovacího kódu SMS (POST /api/verify/send). Kód vygeneruje a ověří TopSMS, u vás se neukládá.
     * Testovací API klíč nic neodešle a vrátí kód v poli testCode.
     *
     * @param array<string,mixed> $options Volitelně: brand (max 20 znaků), length (4-8), ttl (60-1800 s),
     *                                     locale (cs, en, de, sk, es, it, pt, pl, fr, nl), from, idempotency_key
     *
     * @return array<string,mixed> ok, id, to, status, expiresAt, messageId, price
     */
    public function verifySend(string $to, array $options = []): array
    {
        $allowed = ['brand', 'length', 'ttl', 'locale', 'from'];
        $payload = ['to' => $to] + array_intersect_key($options, array_flip($allowed));

        return $this->request('POST', '/api/verify/send', $payload, self::idempotencyKey($options));
    }

    /**
     * Ověření kódu zadaného uživatelem (POST /api/verify/check, zdarma).
     *
     * @param string $idOrPhone id z verifySend(), nebo telefonní číslo (ověří se poslední kód na číslo)
     *
     * @return array{valid:bool,status:string,attemptsLeft:int,id:string}
     */
    public function verifyCheck(string $idOrPhone, string $code): array
    {
        $key = strpos($idOrPhone, '+') === 0 ? 'to' : 'id';

        return $this->request('POST', '/api/verify/check', [$key => $idOrPhone, 'code' => $code]);
    }

    /**
     * Výpis odeslaných zpráv a útraty podle API klíčů za měsíc (GET /api/usage).
     *
     * @param string|null $month RRRR-MM, výchozí aktuální měsíc
     *
     * @return array<string,mixed> ok, month, keys[], total
     */
    public function usage(?string $month = null): array
    {
        return $this->request('GET', '/api/usage' . ($month !== null ? '?month=' . rawurlencode($month) : ''));
    }

    /**
     * Stav doručení zprávy (polling). Přijímá interní `id` i `externalId`.
     *
     * @return array{id:string,externalId:?string,to:string,from:string,text:string,status:string,price:float,carrier:?string,createdAt:string,deliveredAt:?string,failedAt:?string,errorMessage:?string}
     *
     * @throws TopSmsException 404 = zpráva nenalezena
     */
    public function status(string $id): array
    {
        return $this->request('GET', '/api/sms/status/' . rawurlencode($id));
    }

    /**
     * Seznam odeslaných zpráv, nejnovější první (GET /api/sms/messages, scope read).
     * Filtry: since, until (datum 2026-11-01 nebo ISO 8601), status (např. "failed,expired"), to, from, job_id,
     * limit (1-200, výchozí 50), cursor (next_cursor z předchozí odpovědi).
     *
     * @param array<string,string|int> $filters
     * @return array{messages:array<int,array<string,mixed>>,has_more:bool,next_cursor:?string}
     */
    public function messages(array $filters = []): array
    {
        $allowed = ['since', 'until', 'status', 'to', 'from', 'job_id', 'limit', 'cursor'];
        $query = array_intersect_key($filters, array_flip($allowed));
        $qs = $query ? '?' . http_build_query($query) : '';
        return $this->request('GET', '/api/sms/messages' . $qs);
    }

    /**
     * Aktuální zůstatek kreditu a cena za SMS v měně účtu (pole currency: CZK nebo EUR).
     *
     * @return array{ok:bool,credit:float,currency:string,smsPrice:float}
     */
    public function credit(): array
    {
        return $this->request('GET', '/api/credit');
    }

    /**
     * Ověření podpisu příchozího webhooku (hlavička X-TopSMS-Signature).
     *
     * ```php
     * $raw = file_get_contents('php://input');
     * $sig = $_SERVER['HTTP_X_TOPSMS_SIGNATURE'] ?? '';
     * if (!TopSmsClient::verifyWebhookSignature($raw, $sig, $webhookSecret)) {
     *     http_response_code(401);
     *     exit;
     * }
     * ```
     */
    public static function verifyWebhookSignature(string $rawBody, string $signatureHeader, string $webhookSecret): bool
    {
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $webhookSecret);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * @param array<string,mixed> $options
     *
     * @return array<string,mixed>
     */
    private static function bodyOptions(array $options): array
    {
        $out = [];
        if (isset($options['send_at'])) {
            $at = $options['send_at'];
            $out['send_at'] = $at instanceof \DateTimeInterface ? $at->format(DATE_ATOM) : (string) $at;
        }
        if (isset($options['quiet_hours'])) {
            // true = 20:00-08:00 (Europe/Prague), nebo vlastní okno "21:00-07:30"
            $out['quiet_hours'] = is_string($options['quiet_hours']) ? $options['quiet_hours'] : (bool) $options['quiet_hours'];
        }
        foreach (['smart_encoding', 'ignore_optout', 'dry_run'] as $flag) {
            if (isset($options[$flag])) {
                $out[$flag] = (bool) $options[$flag];
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $options
     */
    private static function idempotencyKey(array $options): ?string
    {
        return isset($options['idempotency_key']) && $options['idempotency_key'] !== '' ? (string) $options['idempotency_key'] : null;
    }

    /**
     * @param array<string,mixed>|null $payload
     *
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $payload = null, ?string $idempotencyKey = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        if ($ch === false) {
            throw new TopSmsException('Nepodařilo se inicializovat cURL.');
        }

        $headers = [
            'Authorization: Bearer ' . $this->clientId . ':' . $this->secret,
            'Accept: application/json',
            'User-Agent: topsms-php/' . self::VERSION,
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $retryAfter = null;

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = (int) trim(substr($line, 12));
                }

                return strlen($line);
            },
        ]);

        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                curl_close($ch);
                throw new TopSmsException('Payload nelze serializovat do JSON.');
            }
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            throw new TopSmsException('Síťová chyba: ' . $error, 0);
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new TopSmsException('Neplatná odpověď serveru (HTTP ' . $httpCode . ').', $httpCode);
        }

        if ($httpCode >= 400) {
            $message = isset($data['error']) ? (string) $data['error'] : 'HTTP ' . $httpCode;
            throw new TopSmsException($message, $httpCode, $data, $retryAfter);
        }

        return $data;
    }
}
