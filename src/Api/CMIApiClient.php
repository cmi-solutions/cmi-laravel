<?php

declare(strict_types=1);

namespace CMI\Api;

use Closure;
use CMI\Api\Http\HttpPost;
use CMI\Exceptions\CMIApiException;
use CMI\Exceptions\CMIValidationException;
use CMI\Support\Amount;
use CMI\Support\Currency;
use LogicException;
use SensitiveParameter;
use Stringable;

/**
 * CMI back-office API client (API kit): capture (PostAuth), refund (Credit), void, order status
 * and order history, through CMI's XML API (CC5).
 *
 * It uses an API user (name and password created for API access in CMI's back office) and the
 * API URL, both given by CMI, not the store key. Run it on your server only.
 *
 * Every operation sends one request and never retries. A refused operation is a result
 * (approved === false); a CMIApiException means no usable answer came back. After a
 * CMIApiException on postAuth(), refund() or void(), CMI may still have done it: call
 * orderStatus() (or orderHistory()) before sending it again.
 */
final class CMIApiClient
{
    public const MAX_ORDER_ID_LENGTH = 64;

    private readonly CC5Transport $transport;

    /**
     * @param string                                   $apiUrl   URL of CMI's XML API, https:// only (plain http only for localhost)
     * @param string                                   $clientId Merchant ID (ClientId), up to 15 characters
     * @param string                                   $username API user name
     * @param string                                   $password API user password (kept in a SecretString, never logged)
     * @param float|int                                $timeout  Seconds allowed for the call (connection and answer). Default 30, max 300.
     * @param HttpPost|Closure|null                    $http     Optional HTTP client (or a closure with the same signature as
     *                                                           HttpPost::post()). It must not follow redirects.
     */
    public function __construct(
        ?string $apiUrl,
        string|int|null $clientId,
        ?string $username,
        #[SensitiveParameter] ?string $password,
        float|int $timeout = CC5Transport::DEFAULT_TIMEOUT,
        HttpPost|Closure|null $http = null,
    ) {
        $this->transport = new CC5Transport(
            $apiUrl,
            is_int($clientId) ? (string) $clientId : $clientId,
            $username,
            $password,
            $timeout,
            $http,
        );
    }

    /**
     * Capture a pre-authorized order (PostAuth). Leave $amount out to capture the whole
     * authorized amount; a smaller amount captures part of it.
     *
     * @throws CMIApiException|CMIValidationException
     */
    public function postAuth(string $orderId, int|float|string|Stringable|null $amount = null): CMITransactionResult
    {
        $oid = self::orderId($orderId);
        $elements = [['Type', 'PostAuth'], ['OrderId', $oid]];
        if ($amount !== null) {
            $elements[] = ['Total', self::positiveAmount($amount, 'capture')];
        }

        return $this->transaction('postAuth', $oid, $elements);
    }

    /**
     * Refund a captured order (Credit). Leave $amount out to refund the whole order. Several
     * partial refunds are allowed, up to the captured amount. $currency ("504" or "MAD", default
     * MAD) goes with $amount only.
     *
     * @throws CMIApiException|CMIValidationException
     */
    public function refund(string $orderId, int|float|string|Stringable|null $amount = null, ?string $currency = null): CMITransactionResult
    {
        $oid = self::orderId($orderId);
        $elements = [['Type', 'Credit'], ['OrderId', $oid]];
        if ($amount !== null) {
            $numeric = Currency::numeric($currency ?? '504');
            if ($numeric === null) {
                throw new CMIValidationException("Unsupported currency \"{$currency}\".");
            }
            $elements[] = ['Total', self::positiveAmount($amount, 'refund')];
            $elements[] = ['Currency', $numeric];
        } elseif ($currency !== null) {
            throw new CMIValidationException(
                'currency is only used with amount (a partial refund). Leave both out for a full refund, or give the amount to refund.',
            );
        }

        return $this->transaction('refund', $oid, $elements);
    }

    /**
     * Cancel (void) an order's pre-authorization, capture, sale or refund.
     *
     * @throws CMIApiException|CMIValidationException
     */
    public function void(string $orderId): CMITransactionResult
    {
        $oid = self::orderId($orderId);

        return $this->transaction('void', $oid, [['Type', 'Void'], ['OrderId', $oid]]);
    }

    /**
     * Query an order's status. Nothing changes on CMI's side.
     *
     * CMI reports the order's last successful transaction, or its last failed one when none
     * succeeded. For a transient status (pending, reversal_required, processing), query again
     * later (CMI suggests every 5 minutes).
     *
     * @throws CMIApiException|CMIValidationException
     */
    public function orderStatus(string $orderId): CMIOrderStatusResult
    {
        $oid = self::orderId($orderId);
        $answer = $this->transport->send('orderStatus', $oid, [['OrderId', $oid], ['Extra', [['ORDERSTATUS', 'QUERY']]]]);
        $base = self::base($answer);
        if (!self::isApproved($base)) {
            return new CMIOrderStatusResult(...$base, found: false);
        }

        // Separate Extra elements win; the ORDERSTATUS name:value text fills any gap.
        $extra = $answer['extra'];
        $merged = ($extra['ORDERSTATUS'] ?? '') !== '' ? OrderStatusParser::parseOrderStatusText($extra['ORDERSTATUS']) : [];
        foreach ($extra as $key => $value) {
            if ($value !== '' || !array_key_exists($key, $merged)) {
                $merged[$key] = $value;
            }
        }

        return new CMIOrderStatusResult(
            ...$base,
            found: true,
            transaction: OrderStatusParser::transactionFromStatusFields($merged),
            maskedPan: self::optional($extra['PAN'] ?? null),
        );
    }

    /**
     * List every transaction of an order (authorizations, captures, refunds, voids).
     *
     * @throws CMIApiException|CMIValidationException
     */
    public function orderHistory(string $orderId): CMIOrderHistoryResult
    {
        $oid = self::orderId($orderId);
        $answer = $this->transport->send('orderHistory', $oid, [['OrderId', $oid], ['Extra', [['ORDERHISTORY', 'QUERY']]]]);
        $base = self::base($answer);
        $found = self::isApproved($base);
        $transactions = $found
            ? array_map(OrderStatusParser::parseHistoryLine(...), OrderStatusParser::historyLines($answer['extra']))
            : [];

        return new CMIOrderHistoryResult(...$base, found: $found, transactions: $transactions);
    }

    /**
     * @param list<array{0: string, 1: string|list<array{0: string, 1: mixed}>}> $elements
     */
    private function transaction(string $operation, string $orderId, array $elements): CMITransactionResult
    {
        $answer = $this->transport->send($operation, $orderId, $elements);
        $base = self::base($answer);
        $fields = $answer['fields'];
        $extra = $answer['extra'];

        return new CMITransactionResult(
            ...$base,
            approved: self::isApproved($base),
            transId: self::optional($fields['TransId'] ?? null),
            groupId: self::optional($fields['GroupId'] ?? null),
            authCode: self::optional($fields['AuthCode'] ?? null),
            hostRefNum: self::optional($fields['HostRefNum'] ?? null),
            settleId: self::optional($extra['SETTLEID'] ?? null),
            transactionDate: self::optional($extra['TRXDATE'] ?? null),
            cardBrand: self::optional($extra['CARDBRAND'] ?? null),
            cardIssuer: self::optional($extra['CARDISSUER'] ?? null),
        );
    }

    /**
     * @param  array{fields: array<string, string>, extra: array<string, string>} $answer
     * @return array{response: string, procReturnCode: string, message: string|null, errorCode: string|null, orderId: string|null, fields: array<string, string>, extra: array<string, string>}
     */
    private static function base(array $answer): array
    {
        $fields = $answer['fields'];
        $extra = $answer['extra'];

        return [
            'response' => $fields['Response'] ?? '',
            'procReturnCode' => $fields['ProcReturnCode'] ?? '',
            'message' => self::optional($fields['ErrMsg'] ?? null),
            'errorCode' => self::optional($extra['ERRORCODE'] ?? $fields['ERRORCODE'] ?? null),
            'orderId' => self::optional($fields['OrderId'] ?? null),
            'fields' => $fields,
            'extra' => $extra,
        ];
    }

    /** @param array{response: string, procReturnCode: string} $base */
    private static function isApproved(array $base): bool
    {
        return $base['response'] === 'Approved' && $base['procReturnCode'] === '00';
    }

    private static function optional(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    private static function orderId(mixed $value): string
    {
        return CC5Transport::requireText($value, 'orderId', self::MAX_ORDER_ID_LENGTH);
    }

    private static function positiveAmount(int|float|string|Stringable $value, string $operation): string
    {
        $amount = Amount::format($value);
        if (str_starts_with($amount, '-') || preg_match('/^0+\.00$/D', $amount) === 1) {
            throw new CMIValidationException(sprintf(
                'The %s amount must be greater than 0 (got "%s").',
                $operation,
                is_float($value) ? (string) $value : (string) $value,
            ));
        }

        return $amount;
    }

    /** The API URL in use. */
    public function getApiUrl(): string
    {
        return $this->transport->describe()['apiUrl'];
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->transport->describe();
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('CMIApiClient cannot be serialized: it holds the CMI API password.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('CMIApiClient cannot be unserialized.');
    }
}
