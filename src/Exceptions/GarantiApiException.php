<?php

namespace CashierGaranti\Exceptions;

use Exception;
use Throwable;

/**
 * Transport-level failure talking to Garanti (connection error, timeout, 5xx, non-JSON).
 * Garanti business errors (declines, validation) are returned as data, not thrown.
 */
class GarantiApiException extends Exception
{
    public int $httpStatus = 0;

    public string $body = '';

    public static function invalidResponse(string $path, int $status, string $body): static
    {
        $exception = new static("Garanti returned an invalid response for {$path} (HTTP {$status}).");
        $exception->httpStatus = $status;
        $exception->body = mb_substr($body, 0, 2000);

        return $exception;
    }

    public static function connectionFailed(string $path, Throwable $previous): static
    {
        return new static("Could not connect to Garanti for {$path}: {$previous->getMessage()}", 0, $previous);
    }
}
