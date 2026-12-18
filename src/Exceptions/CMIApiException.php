<?php

declare(strict_types=1);

namespace CMI\Exceptions;

use RuntimeException;

/**
 * No usable answer came back from CMI's XML API.
 *
 * $code is TIMEOUT, NETWORK, HTTP_STATUS or INVALID_RESPONSE. A declined or refused operation
 * is NOT an exception: it is a result with approved === false.
 *
 * The request may still have reached CMI. After any CMIApiException on an operation that
 * moves money (capture, refund, void), the outcome is unknown: query the order status
 * before sending it again, or the money may move twice.
 */
final class CMIApiException extends RuntimeException implements CMIException
{
    public const TIMEOUT = 'TIMEOUT';
    public const NETWORK = 'NETWORK';
    public const HTTP_STATUS = 'HTTP_STATUS';
    public const INVALID_RESPONSE = 'INVALID_RESPONSE';

    /**
     * @param string   $errorCode  TIMEOUT, NETWORK, HTTP_STATUS or INVALID_RESPONSE
     * @param string   $operation  The operation that failed, e.g. "refund"
     * @param int|null $httpStatus HTTP status, for HTTP_STATUS errors
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly string $operation,
        string $message,
        public readonly ?int $httpStatus = null,
    ) {
        // No previous exception is chained: the HTTP client's frames may hold the request body,
        // which carries the API password.
        parent::__construct($message);
    }
}
