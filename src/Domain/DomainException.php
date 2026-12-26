<?php

declare(strict_types=1);

namespace Everrond\Domain;

use RuntimeException;

/**
 * Domain rule violation with an HTTP-friendly status code and i18n error code.
 */
final class DomainException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'domain_error',
        public readonly int $statusCode = 400,
    ) {
        parent::__construct($message);
    }
}
