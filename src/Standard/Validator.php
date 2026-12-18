<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Exceptions\CMIValidationException;
use CMI\Support\Amount;
use CMI\Support\Currency;
use CMI\Support\Values;
use CMI\Support\Validation;

/**
 * Validation of the gateway configuration and of payment requests.
 *
 * @internal
 */
final class Validator
{
    public const STORE_TYPES = [
        '3d', '3d_pay', '3d_half', '3d_full', '3d_hosting', '3d_pay_hosting', 'pay_hosting', 'pay', 'opt_pay_hosting',
    ];

    public const TRAN_TYPES = ['preauth', 'auth', 'postauth', 'void', 'credit'];

    /** Configuration keys, compared case-insensitively and without "_": storeKey = store_key. */
    public const CONFIG_FIELDS = [
        'storekey' => 'storeKey',
        'clientid' => 'clientId',
        'gatewayurl' => 'gatewayUrl',
        'storetype' => 'storetype',
        'trantype' => 'trantype',
        'accounttype' => 'accountType',
        'callbackurl' => 'callbackUrl',
        'confirmationmode' => 'confirmationMode',
    ];

    /** Lower-cased field name => canonical CMI name. Other (custom) fields are kept as they are. */
    public const PAYMENT_REQUEST_FIELDS = [
        'amount' => 'amount',
        'oid' => 'oid',
        'okurl' => 'okUrl',
        'failurl' => 'failUrl',
        'shopurl' => 'shopUrl',
        'email' => 'email',
        'billtoname' => 'BillToName',
        'currency' => 'currency',
        'lang' => 'lang',
        'hashalgorithm' => 'hashAlgorithm',
        'tel' => 'tel',
        'rnd' => 'rnd',
        'encoding' => 'encoding',
        'autoredirect' => 'AutoRedirect',
        'billtocity' => 'BillToCity',
        'billtocountry' => 'BillToCountry',
        'billtostreet1' => 'BillToStreet1',
        'billtostateprov' => 'BillToStateProv',
        'billtopostalcode' => 'BillToPostalCode',
        'billtotelvoice' => 'BillToTelVoice',
        'billtocompany' => 'BillToCompany',
        'billtostreet2' => 'BillToStreet2',
        'billtostreet3' => 'BillToStreet3',
        'amountcur' => 'amountCur',
        'symbolcur' => 'symbolCur',
        'description' => 'description',
        'sessiontimeout' => 'sessiontimeout',
        'redirectget' => 'redirectGet',
        'callbackresponse' => 'CallbackResponse',
    ];

    private const BILLING_LIMITS = [
        'BillToCompany' => 255,
        'BillToStreet1' => 255,
        'BillToStreet2' => 255,
        'BillToStreet3' => 255,
        'BillToCity' => 64,
        'BillToStateProv' => 32,
        'BillToPostalCode' => 32,
        'BillToCountry' => 3,
    ];

    // ------------------------------------------------------------------ configuration

    /**
     * Map raw configuration keys to the constructor's argument names, rejecting unknown and
     * duplicate fields.
     *
     * @param  array<array-key, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalizeConfig(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $key => $value) {
            $name = self::CONFIG_FIELDS[strtolower(str_replace('_', '', (string) $key))] ?? null;
            if ($name === null) {
                throw new CMIValidationException(sprintf(
                    'Unknown configuration field detected: "%s". The configuration must only contain valid schema fields.',
                    $key,
                ));
            }
            if (array_key_exists($name, $normalized)) {
                throw new CMIValidationException(sprintf(
                    'Duplicate configuration field detected: "%s" maps to the same field as a previously provided key ("%s"). Ensure each field is provided only once.',
                    $key,
                    $name,
                ));
            }
            $normalized[$name] = $value;
        }

        return $normalized;
    }

    private static function requireText(mixed $value, string $name): string
    {
        if (is_bool($value) || $value === null || $value === '') {
            throw new CMIValidationException("Missing required config field: {$name}");
        }
        if ($name === 'clientId' && is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            throw new CMIValidationException("{$name} must be a string");
        }

        return $value;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string|null}
     *                                                                                       storeKey, clientId, gatewayUrl, storetype, trantype, callbackUrl
     */
    public static function validateConfig(
        mixed $storeKey,
        mixed $clientId,
        mixed $gatewayUrl,
        mixed $storetype,
        mixed $trantype,
        mixed $callbackUrl,
    ): array {
        $storeKey = self::requireText($storeKey, 'storeKey');
        $clientId = self::requireText($clientId, 'clientId');
        $gatewayUrl = self::requireText($gatewayUrl, 'gatewayUrl');
        $storetype = self::requireText($storetype, 'storetype');
        $trantype = self::requireText($trantype, 'trantype');

        if (!Validation::isDigits($clientId)) {
            throw new CMIValidationException("clientId must be numeric: {$clientId}");
        }
        $clientId = Values::trim($clientId);

        if (!Validation::isValidUrl($gatewayUrl) || !Validation::hasHttpProtocol($gatewayUrl)) {
            throw new CMIValidationException("Invalid gatewayUrl: {$gatewayUrl} or missing http/https protocol");
        }
        if (!Validation::isSecureOrLocalUrl($gatewayUrl)) {
            throw new CMIValidationException("gatewayUrl must use https:// (got {$gatewayUrl}). Plain http is only allowed for localhost.");
        }

        if ($callbackUrl !== null && $callbackUrl !== '') {
            if (!is_string($callbackUrl) || !Validation::isValidUrl($callbackUrl) || !Validation::hasHttpProtocol($callbackUrl)) {
                throw new CMIValidationException(sprintf('Invalid callbackUrl: %s or missing http/https protocol', Values::string(is_scalar($callbackUrl) ? $callbackUrl : get_debug_type($callbackUrl))));
            }
            if (!Validation::isSecureOrLocalUrl($callbackUrl)) {
                throw new CMIValidationException("callbackUrl must use https:// (got {$callbackUrl}). Plain http is only allowed for localhost.");
            }
        } else {
            $callbackUrl = null;
        }

        if (!in_array(strtolower($storetype), self::STORE_TYPES, true)) {
            throw new CMIValidationException(sprintf(
                'Unsupported store type: "%s". Supported types (case-insensitive): %s',
                $storetype,
                implode(', ', self::STORE_TYPES),
            ));
        }
        if (!in_array(strtolower($trantype), self::TRAN_TYPES, true)) {
            throw new CMIValidationException(sprintf(
                'Unsupported transaction type: "%s". Supported types (case-insensitive): %s',
                $trantype,
                implode(', ', self::TRAN_TYPES),
            ));
        }

        return [$storeKey, $clientId, $gatewayUrl, $storetype, $trantype, $callbackUrl];
    }

    public static function accountType(mixed $value): AccountType
    {
        if ($value instanceof AccountType) {
            return $value;
        }
        if ($value === null || $value === '') {
            return AccountType::Inshore;
        }
        $type = is_string($value) ? AccountType::tryFrom(strtolower($value)) : null;
        if ($type === null) {
            throw new CMIValidationException(sprintf(
                'Unsupported account type: "%s". Supported types: inshore, offshore',
                is_scalar($value) ? (string) $value : get_debug_type($value),
            ));
        }

        return $type;
    }

    public static function confirmationMode(mixed $value): ConfirmationMode
    {
        if ($value instanceof ConfirmationMode) {
            return $value;
        }
        if ($value === null || $value === '') {
            return ConfirmationMode::Manual;
        }
        $mode = is_string($value) ? ConfirmationMode::tryFrom(strtolower($value)) : null;
        if ($mode === null) {
            throw new CMIValidationException(sprintf(
                'Unsupported confirmation mode: "%s". Supported modes (case-insensitive): auto, manual',
                is_scalar($value) ? (string) $value : get_debug_type($value),
            ));
        }

        return $mode;
    }

    // ------------------------------------------------------------------ payment requests

    /**
     * Known fields (shopurl, OKURL...) get their canonical name (shopUrl, okUrl); custom fields
     * are kept as they are. Two keys for the same field are an error.
     *
     * @param  array<array-key, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalizeRequest(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $key => $value) {
            $key = (string) $key;
            $canonical = self::PAYMENT_REQUEST_FIELDS[strtolower($key)] ?? $key;
            if (array_key_exists($canonical, $normalized)) {
                throw new CMIValidationException(sprintf(
                    'Duplicate field detected: "%s" maps to the same field as a previously provided key ("%s"). Ensure each field is provided only once.',
                    $key,
                    $canonical,
                ));
            }
            $normalized[$canonical] = $value;
        }

        return $normalized;
    }

    /**
     * Field names must be unique case-insensitively ("BillToName" and "billtoname" clash).
     *
     * @param array<array-key, mixed> $fields
     */
    public static function checkDuplicateFields(array $fields): void
    {
        $seen = [];
        $duplicates = [];
        foreach (array_keys($fields) as $key) {
            $lower = strtolower((string) $key);
            if (isset($seen[$lower])) {
                $duplicates[] = (string) $key;
            } else {
                $seen[$lower] = true;
            }
        }
        if ($duplicates !== []) {
            throw new CMIValidationException(sprintf(
                'Duplicate fields detected (case-insensitive): %s. Ensure each field is provided only once.',
                implode(', ', $duplicates),
            ));
        }
    }

    private static function isBlank(mixed $value): bool
    {
        return !is_string($value) || Values::trim($value) === '';
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) || $value === null ? Values::string($value) : get_debug_type($value);
    }

    /**
     * Validate a normalized payment request (see normalizeRequest()).
     *
     * @param array<string, mixed> $request
     */
    public static function validateRequest(array $request, AccountType $accountType = AccountType::Inshore): void
    {
        self::checkDuplicateFields($request);

        $amount = $request['amount'] ?? null;
        if ($amount === null) {
            throw new CMIValidationException('Amount is required');
        }
        if (is_string($amount)) {
            if (preg_match('/^-?[0-9]*\.?[0-9]+$/D', Values::trim($amount)) !== 1) {
                throw new CMIValidationException(sprintf('Invalid amount format: "%s". Amount must contain only numeric characters.', $amount));
            }
            $prefix = Values::numberPrefix($amount);
            $numeric = $prefix !== null ? (float) $prefix : NAN;
        } elseif (is_int($amount) || is_float($amount)) {
            $numeric = (float) $amount;
        } else {
            throw new CMIValidationException(sprintf('Invalid amount: "%s". Must be a valid number.', self::show($amount)));
        }
        if (is_nan($numeric) || is_infinite($numeric)) {
            throw new CMIValidationException(sprintf('Invalid amount: "%s". Must be a valid number.', self::show($amount)));
        }
        // Any amount greater than 0, once rounded to the cent as it is posted to CMI ("0.004" would be "0.00").
        $posted = Amount::format($amount);
        if (str_starts_with($posted, '-') || preg_match('/^0+\.00$/D', $posted) === 1) {
            throw new CMIValidationException(sprintf(
                'Amount must be greater than 0 (got "%s", which is sent to CMI as "%s").',
                self::show($amount),
                $posted,
            ));
        }

        $redirectHelp = 'Must be a valid http/https URL or a mobile deeplink (e.g., myapp://success)';
        foreach (['shopUrl', 'okUrl', 'failUrl'] as $name) {
            $value = $request[$name] ?? null;
            if (!Values::truthy($value) || !Validation::isValidRedirectUrl($value)) {
                throw new CMIValidationException("Valid {$name} is required. {$redirectHelp}");
            }
        }

        $email = $request['email'] ?? null;
        if (!Values::truthy($email) || !Validation::isValidEmail($email)) {
            throw new CMIValidationException('Valid email is required');
        }
        /** @var string $email */
        if (Values::length($email) > 64) {
            throw new CMIValidationException('email cannot exceed 64 characters');
        }

        $billToName = $request['BillToName'] ?? null;
        if (!is_string($billToName) || Values::trim($billToName) === '') {
            throw new CMIValidationException('BillToName is required');
        }
        if (Values::length($billToName) > 255) {
            throw new CMIValidationException('BillToName cannot exceed 255 characters');
        }

        $currency = $request['currency'] ?? null;
        if (!Values::truthy($currency) || !Currency::isSupported($currency)) {
            throw new CMIValidationException(sprintf(
                'Unsupported currency: %s. Must be a valid currency code (e.g., "MAD") or numeric code (e.g., "504"). Check the supported currencies list.',
                self::show($currency),
            ));
        }

        $amountCur = $request['amountCur'] ?? null;
        $symbolCur = $request['symbolCur'] ?? null;
        $isMad = Currency::isMoroccanDirham($currency);
        if ($accountType === AccountType::Inshore) {
            if (!$isMad) {
                throw new CMIValidationException(
                    "Inshore accounts only accept MAD as the processing currency.\n"
                    . "Use currency: \"504\" or \"MAD\".\n"
                    . 'For multi-currency display, use amountCur and symbolCur fields.',
                );
            }
        } elseif ($isMad) {
            throw new CMIValidationException('Offshore accounts cannot use MAD as processing currency.');
        } elseif ($amountCur !== null || $symbolCur !== null) {
            throw new CMIValidationException(
                'Offshore accounts cannot use amountCur or symbolCur fields because they already use a custom processing currency.',
            );
        }

        $hasAmountCur = $amountCur !== null && Values::toNumber($amountCur) > 0;
        $hasSymbolCur = is_string($symbolCur) && Values::trim($symbolCur) !== '';
        if ($hasAmountCur !== $hasSymbolCur) {
            throw new CMIValidationException(
                "amountCur and symbolCur must be provided together.\n"
                . 'Either provide both (for foreign currency display) or neither (MAD only).',
            );
        }
        if ($hasSymbolCur) {
            if (!Currency::isSupported($symbolCur)) {
                throw new CMIValidationException("Invalid symbolCur: {$symbolCur}. Must be a valid currency code.");
            }
            if (Currency::isMoroccanDirham($symbolCur)) {
                throw new CMIValidationException(
                    "symbolCur should not be MAD since the main currency is already MAD.\n"
                    . 'For MAD-only payments, omit amountCur and symbolCur fields.',
                );
            }
        }

        $lang = $request['lang'] ?? null;
        if (Values::truthy($lang) && Currency::language($lang) === null) {
            throw new CMIValidationException(sprintf('Unsupported language: %s. Check the supported languages list.', self::show($lang)));
        }

        if (Values::truthy($request['phone'] ?? null)) {
            throw new CMIValidationException("The 'phone' field is not supported by CMI. Use 'tel' instead.");
        }

        $tel = $request['tel'] ?? null;
        if (Values::truthy($tel)) {
            if (!is_string($tel) || !Validation::isPhoneNumber($tel) || Values::trim($tel) === '') {
                throw new CMIValidationException('Invalid phone number format');
            }
            if (Values::length($tel) > 32) {
                throw new CMIValidationException('tel cannot exceed 32 characters');
            }
        }

        foreach (['oid' => 64, 'rnd' => 20] as $field => $max) {
            $value = $request[$field] ?? null;
            if ($value !== null) {
                if (self::isBlank($value)) {
                    throw new CMIValidationException("{$field} must be a non-empty string when provided");
                }
                /** @var string $value */
                if (Values::length($value) > $max) {
                    throw new CMIValidationException("{$field} cannot exceed {$max} characters");
                }
            }
        }

        $hashAlgorithm = $request['hashAlgorithm'] ?? null;
        if ($hashAlgorithm !== null) {
            if (self::isBlank($hashAlgorithm)) {
                throw new CMIValidationException("hashAlgorithm cannot be empty when provided. Use 'ver3' or omit the field for default.");
            }
            if ($hashAlgorithm !== 'ver3') {
                throw new CMIValidationException("hashAlgorithm must be 'ver3'");
            }
        }

        $encoding = $request['encoding'] ?? null;
        if ($encoding !== null) {
            if (self::isBlank($encoding)) {
                throw new CMIValidationException("encoding cannot be empty when provided. Use 'UTF-8' or omit the field for default.");
            }
            if ($encoding !== 'UTF-8') {
                throw new CMIValidationException("encoding must be 'UTF-8'");
            }
        }

        $autoRedirect = $request['AutoRedirect'] ?? null;
        if ($autoRedirect !== null && !is_bool($autoRedirect)) {
            throw new CMIValidationException('AutoRedirect must be a boolean (true or false)');
        }

        $timeout = $request['sessiontimeout'] ?? null;
        if ($timeout !== null) {
            if (!(is_int($timeout) || is_float($timeout)) || !is_finite((float) $timeout)) {
                throw new CMIValidationException('sessiontimeout must be a number (seconds). Min: 30, Max: 2700, Default: 1800.');
            }
            if ($timeout < 30 || $timeout > 2700) {
                throw new CMIValidationException(sprintf('sessiontimeout must be between 30 and 2700 seconds (got %s).', Values::string($timeout)));
            }
        }

        foreach (self::BILLING_LIMITS as $field => $maxLength) {
            $value = $request[$field] ?? null;
            if ($value !== null) {
                if (self::isBlank($value)) {
                    throw new CMIValidationException("{$field} must be a non-empty string");
                }
                /** @var string $value */
                if (Values::length($value) > $maxLength) {
                    throw new CMIValidationException("{$field} cannot exceed {$maxLength} characters");
                }
            }
        }
    }
}
