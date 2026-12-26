<?php

namespace MalipoOne\Exceptions;

use RuntimeException;

class MalipoOneException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $statusCode = 0,
        private readonly array $errors = [],
        ?\Throwable $previous = null,
        private readonly ?int $retryAfter = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * The API's machine-readable `error` code, e.g. `duplicate_reference` or
     * `ip_not_allowed`. Null when the response carried none.
     */
    public function getErrorCode(): ?string
    {
        return $this->errors['error'] ?? null;
    }

    /** Seconds to wait before retrying, when the API sent a Retry-After header. */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
