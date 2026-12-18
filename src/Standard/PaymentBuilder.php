<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Exceptions\CMIValidationException;
use CMI\Support\Amount;
use CMI\Support\Currency;
use CMI\Support\Values;
use CMI\Support\Log;
use CMI\Support\SecretString;

/**
 * Turns a payment request into the exact parameters posted to CMI, hash included.
 *
 * @internal
 */
final class PaymentBuilder
{
    /** Optional payment request fields (billing + tel), with their maximum lengths. */
    public const OPTIONAL_PAYMENT_FIELDS = [
        'BillToCompany' => 255,
        'BillToStreet1' => 255,
        'BillToStreet2' => 255,
        'BillToStreet3' => 255,
        'BillToCity' => 64,
        'BillToCountry' => 3,
        'BillToStateProv' => 32,
        'BillToPostalCode' => 32,
        'BillToTelVoice' => 255,
        'description' => 125,
        'tel' => 32,
    ];

    /** Fields handled explicitly by the builder (never passed through as custom fields). */
    private const STANDARD_FIELDS = [
        'amount', 'oid', 'okUrl', 'failUrl', 'shopUrl', 'email', 'BillToName', 'rnd', 'encoding',
        'currency', 'lang', 'hashAlgorithm', 'AutoRedirect', 'amountCur', 'symbolCur',
        'sessiontimeout', 'redirectGet', 'CallbackResponse',
    ];

    /** Billing fields CMI's reference 2.SendData.php cleans with str_without_accents(). */
    public const PHP_CLEANED_BILLING_FIELDS = [
        'BillToName', 'BillToCompany', 'BillToStreet1', 'BillToCity', 'BillToStateProv', 'BillToPostalCode', 'BillToCountry',
    ];

    public const MAX_CUSTOM_FIELD_LENGTH = 255;

    private const RND_ALPHABET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public function __construct(
        private readonly string $clientId,
        private readonly SecretString $storeKey,
        private readonly string $storetype,
        private readonly string $trantype,
        private readonly AccountType $accountType,
        private readonly ?string $callbackUrl,
    ) {
    }

    public static function generateOrderId(): string
    {
        return sprintf('ORD-%d-%s', (int) floor(microtime(true) * 1000), strtoupper(bin2hex(random_bytes(4))));
    }

    /** 20 letters (a-zA-Z), as CMI's rnd field expects. */
    public static function generateRandom(): string
    {
        $rnd = '';
        for ($i = 0; $i < 20; $i++) {
            $rnd .= self::RND_ALPHABET[random_int(0, 51)];
        }

        return $rnd;
    }

    /**
     * @param  array<array-key, mixed> $rawRequest
     * @return array<string, string>
     */
    public function build(array $rawRequest): array
    {
        // null means "not given".
        $request = array_filter(Validator::normalizeRequest($rawRequest), static fn (mixed $v): bool => $v !== null);
        $request = self::cleanBillingFields($request);
        Validator::validateRequest($request, $this->accountType);

        /** @var int|float|string $amount */
        $amount = $request['amount'];
        /** @var string $email */
        $email = $request['email'];
        /** @var string $billToName */
        $billToName = $request['BillToName'];

        $params = [
            'oid' => Values::truthy($request['oid'] ?? null) ? $request['oid'] : self::generateOrderId(),
            'rnd' => Values::truthy($request['rnd'] ?? null) ? $request['rnd'] : self::generateRandom(),
            'clientId' => $this->clientId,
            'trantype' => $this->trantype,
            'amount' => Amount::format($amount),
            'currency' => Currency::numeric($request['currency']) ?? '',
            'storetype' => strtolower($this->storetype),
            'email' => Sanitizer::email($email),
            'BillToName' => Sanitizer::string($billToName, 255),
            'lang' => Currency::language(Values::truthy($request['lang'] ?? null) ? $request['lang'] : 'fr'),
            'okUrl' => $request['okUrl'],
            'failUrl' => $request['failUrl'],
            'shopUrl' => $request['shopUrl'],
            'hashAlgorithm' => $request['hashAlgorithm'] ?? 'ver3',
            'encoding' => $request['encoding'] ?? 'UTF-8',
        ];

        // CallbackResponse=false turns the server-to-server callback off for this payment:
        // the callbackUrl is then not sent.
        if (($request['CallbackResponse'] ?? null) !== false && $this->callbackUrl !== null && $this->callbackUrl !== '') {
            $params['callbackUrl'] = $this->callbackUrl;
        }

        foreach (self::OPTIONAL_PAYMENT_FIELDS as $field => $limit) {
            if (array_key_exists($field, $request)) {
                $params[$field] = Sanitizer::string(Values::string($request[$field]), $limit);
            }
        }

        $params['AutoRedirect'] = ($request['AutoRedirect'] ?? false) ? 'true' : 'false';
        foreach (['redirectGet', 'CallbackResponse', 'sessiontimeout'] as $field) {
            if (array_key_exists($field, $request)) {
                $params[$field] = $request[$field];
            }
        }

        // Offshore accounts don't use amountCur/symbolCur.
        if ($this->accountType !== AccountType::Offshore) {
            $amountCur = $request['amountCur'] ?? null;
            if ($amountCur !== null && Values::toNumber($amountCur) > 0) {
                /** @var int|float|string $amountCur */
                $params['amountCur'] = Amount::format($amountCur);
            }
            if (array_key_exists('symbolCur', $request)) {
                $params['symbolCur'] = Currency::code($request['symbolCur']) ?? '';
            }
        }

        self::addCustomFields($params, $request);

        // Post exactly the values that are hashed: trim every value with PHP's trim(), as
        // 2.SendData.php does for both the form and the hash.
        $final = [];
        foreach ($params as $key => $value) {
            if ($value !== null) {
                $final[(string) $key] = trim(Values::string($value));
            }
        }

        Validator::checkDuplicateFields($final);
        $final['hash'] = Hash::forRequest($final, $this->storeKey);

        return $final;
    }

    /**
     * Apply str_without_accents() to the billing fields PHP cleans. A required field left empty
     * by the cleaning (a name written only in Arabic letters) is an error; an optional one is
     * not sent.
     *
     * @param  array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function cleanBillingFields(array $request): array
    {
        foreach (self::PHP_CLEANED_BILLING_FIELDS as $field) {
            $raw = $request[$field] ?? null;
            if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
                continue; // left to the validator
            }
            $rawText = Values::string($raw);
            $value = Sanitizer::removeAccents($rawText);
            if ($value === '' && Values::trim($rawText) !== '') {
                if ($field === 'BillToName') {
                    // The raw value is not echoed: error messages often end up in logs.
                    throw new CMIValidationException(
                        'BillToName has no character CMI accepts. Use Latin letters, digits, spaces, "-" or "_" (accents are removed automatically).',
                    );
                }
                unset($request[$field]);

                continue;
            }
            $request[$field] = $value;
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $request
     */
    private static function addCustomFields(array &$params, array $request): void
    {
        $existing = [];
        foreach (array_keys($params) as $key) {
            $existing[strtolower($key)] = true;
        }
        $standard = [];
        foreach ([...self::STANDARD_FIELDS, ...array_keys(self::OPTIONAL_PAYMENT_FIELDS)] as $field) {
            $standard[strtolower($field)] = true;
        }

        foreach ($request as $key => $value) {
            $lower = strtolower($key);
            // The hash is always computed by the package: a caller-supplied "hash" is dropped.
            if ($lower === 'hash') {
                Log::warning(sprintf('CMI: custom field "%s" was ignored; the hash is computed by the package.', $key));

                continue;
            }
            if (isset($standard[$lower]) || isset($existing[$lower]) || $value === null) {
                continue;
            }
            $text = Values::string($value);
            if (Values::length($text) > self::MAX_CUSTOM_FIELD_LENGTH) {
                Log::warning(sprintf(
                    'CMI: custom field "%s" exceeded %d characters and was truncated.',
                    $key,
                    self::MAX_CUSTOM_FIELD_LENGTH,
                ));
                $text = Values::cut($text, self::MAX_CUSTOM_FIELD_LENGTH);
            }
            $params[$key] = $text;
        }
    }
}
