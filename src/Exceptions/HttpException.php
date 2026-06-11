<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Error with an explicit HTTP status whose message is always safe to show
 * the client (401, 404, 429, and the explicit API_KEY misconfiguration 500).
 */
class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
