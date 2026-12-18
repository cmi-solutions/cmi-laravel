<?php

declare(strict_types=1);

namespace CMI\Support;

use CMI\Exceptions\CMIValidationException;
use JsonSerializable;
use LogicException;
use SensitiveParameter;
use Stringable;
use WeakMap;

/**
 * A secret value that never shows up in var_dump(), var_export(), print_r(), dd(), logs, JSON,
 * array casts or caches.
 *
 * The value is not even a property of the object (it is kept in a WeakMap), so no dump function
 * can reach it. This protects against *accidental* exposure (a dump, a log line, an error report,
 * a cache), not against code that reads the value on purpose with getValue().
 */
final class SecretString implements JsonSerializable, Stringable
{
    public const MASK = '********';

    /** @var WeakMap<self, string>|null */
    private static ?WeakMap $values = null;

    public function __construct(#[SensitiveParameter] string $value)
    {
        if ($value === '') {
            throw new CMIValidationException('SecretString requires a non-empty string value');
        }
        self::$values ??= new WeakMap();
        self::$values[$this] = $value;
    }

    /** The secret itself. Only for the cryptographic operations of the package. */
    public function getValue(): string
    {
        return self::$values[$this] ?? '';
    }

    /** Constant-time comparison (neither the content nor the length leaks through timing). */
    public function equals(#[SensitiveParameter] string|self $other): bool
    {
        return self::timingSafeEquals($this->getValue(), $other instanceof self ? $other->getValue() : $other);
    }

    /** Length in characters. */
    public function length(): int
    {
        return Values::length($this->getValue());
    }

    /**
     * Constant-time comparison of two strings: both sides are hashed to fixed-length digests
     * first, so neither the value nor the length of either string leaks through timing.
     */
    public static function timingSafeEquals(#[SensitiveParameter] string $a, #[SensitiveParameter] string $b): bool
    {
        return hash_equals(hash('sha256', $a, true), hash('sha256', $b, true));
    }

    public function __toString(): string
    {
        return self::MASK;
    }

    public function jsonSerialize(): string
    {
        return self::MASK;
    }

    /** @return array{value: string} */
    public function __debugInfo(): array
    {
        return ['value' => self::MASK];
    }

    /** A secret is shared, never copied: objects holding it share the same SecretString. */
    private function __clone()
    {
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('SecretString cannot be serialized: secrets must not end up in caches, sessions or queues.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('SecretString cannot be unserialized.');
    }
}
