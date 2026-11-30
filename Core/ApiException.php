<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

/**
 * An expected API failure that ends in a JSON error response.
 */
class ApiException extends \Exception
{
    /** @var int */
    private $status;

    /** @var string */
    private $errorCode;

    /** @var array */
    private $details;

    /** @var array */
    private $headers;

    public function __construct(int $status, string $errorCode, array $details = [], array $headers = [])
    {
        parent::__construct($errorCode, $status);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->headers = $headers;
    }

    public static function unprocessable(string $errorCode, array $details = []): self
    {
        return new self(422, $errorCode, $details);
    }

    public static function notFound(string $errorCode): self
    {
        return new self(404, $errorCode);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getDetails(): array
    {
        return $this->details;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function toPayload(): array
    {
        return array_merge(['error' => $this->errorCode], $this->details);
    }
}
