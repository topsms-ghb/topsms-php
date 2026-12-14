<?php

declare(strict_types=1);

namespace TopSms;

/**
 * Výjimka TopSMS API — nese HTTP kód a surovou odpověď serveru.
 */
class TopSmsException extends \RuntimeException
{
    /** @var int */
    private $httpCode;

    /** @var array<string,mixed>|null */
    private $response;

    /** @var int|null */
    private $retryAfter;

    /**
     * @param array<string,mixed>|null $response
     */
    public function __construct(string $message, int $httpCode = 0, ?array $response = null, ?int $retryAfter = null)
    {
        parent::__construct($message, $httpCode);
        $this->httpCode = $httpCode;
        $this->response = $response;
        $this->retryAfter = $retryAfter;
    }

    /**
     * Strojový kód chyby z odpovědi (např. insufficient_credit, sender_not_allowed, opted_out), pokud ho API poslalo.
     */
    public function getErrorCode(): ?string
    {
        return isset($this->response['code']) ? (string) $this->response['code'] : null;
    }

    /**
     * Po kolika sekundách zkusit požadavek znovu (hlavička Retry-After u HTTP 429), jinak null.
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getResponse(): ?array
    {
        return $this->response;
    }
}
