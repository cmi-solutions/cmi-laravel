<?php

declare(strict_types=1);

namespace CMI\Support;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The package's logger (PSR-3). Silent by default; the Laravel service provider points it at
 * your log channel. It never logs a secret, the hash input or customer data.
 */
final class Log
{
    private static ?LoggerInterface $logger = null;

    /** @var (Closure(): LoggerInterface)|null */
    private static ?Closure $resolver = null;

    public static function setLogger(?LoggerInterface $logger): void
    {
        self::$logger = $logger;
        self::$resolver = null;
    }

    /**
     * Resolve the logger on the first message only (the Laravel provider uses it, so no log
     * channel is created for requests that log nothing).
     *
     * @param (Closure(): LoggerInterface)|null $resolver
     */
    public static function setLoggerResolver(?Closure $resolver): void
    {
        self::$logger = null;
        self::$resolver = $resolver;
    }

    public static function logger(): LoggerInterface
    {
        if (self::$logger === null && self::$resolver !== null) {
            self::$logger = (self::$resolver)();
        }

        return self::$logger ??= new NullLogger();
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        self::logger()->warning($message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::logger()->error($message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function debug(string $message, array $context = []): void
    {
        self::logger()->debug($message, $context);
    }
}
