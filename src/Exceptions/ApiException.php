<?php

namespace Nightround\Monitoring\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The API refused, or could not be reached (status 0).
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $body  what the API answered
     */
    public function __construct(string $message, public readonly int $status, public readonly array $body = [], ?Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
