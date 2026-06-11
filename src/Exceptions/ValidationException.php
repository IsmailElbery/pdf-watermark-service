<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Client input error: rendered as HTTP 422 with the message in the JSON body,
 * so messages must never contain server paths or internals.
 */
class ValidationException extends \RuntimeException
{
}
