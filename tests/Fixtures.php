<?php

declare(strict_types=1);

namespace CMI\Tests;

use CMI\Standard\CMIPaymentGateway;
use CMI\Standard\Hash;

/**
 * Shared test data. php_parity.json holds vectors computed by running CMI's reference PHP
 * scripts (2.SendData.php, callback.php) with the store key "TEST1234". Never edit them by hand.
 */
final class Fixtures
{
    public const CONFIG = [
        'storeKey' => 'TEST1234',
        'clientId' => '600200127',
        'gatewayUrl' => 'https://testpayment.cmi.co.ma/fim/est3Dgate',
        'storetype' => '3d_pay_hosting',
        'trantype' => 'PreAuth',
        'callbackUrl' => 'https://shop.example.ma/callback',
    ];

    public const REQUEST = [
        'amount' => '150.00',
        'currency' => '504',
        'BillToName' => 'Ishak Zail',
        'email' => 'customer@example.com',
        'okUrl' => 'https://shop.example.ma/ok',
        'failUrl' => 'https://shop.example.ma/fail',
        'shopUrl' => 'https://shop.example.ma',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $parity = null;

    /** @return array{store_key: string, request_cases: list<array{name: string, request: array<string, string>, phpHash: string}>, callback_cases: list<array{name: string, fields: array<string, string>, phpAnswer: string}>, accent_cases: array<string, string>} */
    public static function parity(): array
    {
        /** @phpstan-ignore return.type */
        return self::$parity ??= json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/php_parity.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /** @return array<string, string> An authentic, approved callback (PHP-signed). */
    public static function approvedCallback(): array
    {
        return self::parity()['callback_cases'][0]['fields'];
    }

    /** @return array<string, string> An authentic decline (PHP-signed). */
    public static function declinedCallback(): array
    {
        return self::parity()['callback_cases'][1]['fields'];
    }

    /**
     * Re-sign callback fields the way CMI does (HASH over every other field).
     *
     * @param  array<string, string> $fields
     * @return array<string, string>
     */
    public static function sign(array $fields, string $key = 'TEST1234'): array
    {
        $unsigned = array_filter($fields, static fn (string $k): bool => strtolower($k) !== 'hash', ARRAY_FILTER_USE_KEY);

        return [...$unsigned, 'HASH' => Hash::forCallback($unsigned, $key)];
    }

    /** @param array<string, mixed> $overrides */
    public static function gateway(array $overrides = []): CMIPaymentGateway
    {
        return CMIPaymentGateway::fromArray([...self::CONFIG, ...$overrides]);
    }
}
