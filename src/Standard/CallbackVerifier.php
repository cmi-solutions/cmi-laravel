<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Support\Amount;
use CMI\Support\Values;
use CMI\Support\Log;
use CMI\Support\SecretString;
use Throwable;

/**
 * Checks the HASH of a callback (or okUrl/failUrl request) and reads its fields.
 *
 * @internal
 */
final class CallbackVerifier
{
    public function __construct(
        private readonly SecretString $storeKey,
        private readonly ConfirmationMode $confirmationMode,
    ) {
    }

    /** @param array<array-key, mixed> $rawParams */
    public function verify(array $rawParams): CallbackResult
    {
        try {
            // Read every field as text exactly once, so the hash and orderData use the same
            // values. A repeated field (a list) keeps its last value, like $_POST.
            $fields = [];
            foreach ($rawParams as $key => $value) {
                $fields[(string) $key] = Values::fieldString($value);
            }

            $receivedHash = self::resolve($fields, 'HASH', 'hash');
            if ($receivedHash === null) {
                return new CallbackResult(false, CallbackStatus::Failure, false, 'Hash not found in callback');
            }

            // Recalculate the hash over every received field, exactly as CMI's callback.php does.
            $calculated = Hash::forCallback($fields, $this->storeKey);
            if (!SecretString::timingSafeEquals($receivedHash, $calculated)) {
                return new CallbackResult(false, CallbackStatus::Failure, false, 'Hash verification failed - possible tampering');
            }

            $returnCode = $fields['ProcReturnCode'] ?? $fields['ReturnCode'] ?? '';
            $errorMessage = self::resolve($fields, 'ErrMsg', 'errMsg', 'ERRMSG');
            $core = [
                'orderId' => $fields['oid'] ?? null,
                'amount' => Amount::parse($fields['amount'] ?? null),
                'currency' => $fields['currency'] ?? null,
                'transactionId' => self::resolve($fields, 'TransId', 'transId'),
                'returnCode' => $returnCode,
                'response' => self::resolve($fields, 'Response', 'response'),
                'mdStatus' => self::resolve($fields, 'mdStatus', 'MdStatus', 'MDSTATUS'),
                'errorMessage' => $errorMessage,
                'errorCode' => self::resolve($fields, 'ErrCode', 'errcode', 'ERRCODE'),
                'returnOid' => self::resolve($fields, 'ReturnOid', 'returnOid', 'RETURNOID'),
                'clientIp' => self::resolve($fields, 'ClientIp', 'clientIp', 'CLIENTIP'),
            ];

            if ($returnCode === '00') {
                $orderData = new OrderData(
                    ...$core,
                    authCode: self::resolve($fields, 'AuthCode', 'authCode', 'AUTHCODE'),
                    transactionDate: self::resolve($fields, 'EXTRA.TRXDATE', 'EXTRA.trxdate', 'extra.trxdate'),
                    maskedPan: self::resolve($fields, 'MaskedPan', 'maskedPan', 'MASKEDPAN'),
                    cardHolderName: self::resolve($fields, 'cardHolderName', 'CardHolderName', 'CARDHOLDERNAME'),
                    paymentType: self::resolve($fields, 'paymentType', 'PaymentType', 'PAYMENTTYPE'),
                    cardBrand: self::resolve($fields, 'EXTRA.CARDBRAND', 'EXTRA.cardbrand', 'extra.cardbrand'),
                    cardIssuer: self::resolve($fields, 'EXTRA.CARDISSUER', 'EXTRA.cardissuer', 'extra.cardissuer'),
                    cardExpYear: self::resolve($fields, 'EcomPaymentCardExpDateYear', 'ecomPaymentCardExpDateYear'),
                    cardExpMonth: self::resolve($fields, 'EcomPaymentCardExpDateMonth', 'ecomPaymentCardExpDateMonth'),
                    hostRefNum: self::resolve($fields, 'HostRefNum', 'hostRefNum', 'HOSTREFNUM'),
                    acqStan: self::resolve($fields, 'acqStan', 'AcqStan', 'ACQSTAN'),
                    eci: self::resolve($fields, 'eci', 'Eci', 'ECI'),
                    txStatus: self::resolve($fields, 'txstatus', 'txStatus', 'TXSTATUS'),
                );
                $status = $this->confirmationMode === ConfirmationMode::Auto ? CallbackStatus::PostAuth : CallbackStatus::Approved;

                return new CallbackResult(true, $status, true, 'Payment successful', $orderData);
            }

            // Authentic callback for a failed attempt (ProcReturnCode other than "00", or missing).
            // CMI expects the acknowledgement "APPROVED" (see CallbackHandler::getResponse()).
            return new CallbackResult(
                success: false,
                status: CallbackStatus::Declined,
                verified: true,
                message: "Payment failed with return code: {$returnCode}",
                orderData: new OrderData(...$core),
                errorCode: $returnCode,
                errorMessage: $errorMessage,
            );
        } catch (Throwable $error) { // a broken callback must answer FAILURE, never crash
            Log::error('CMI: error verifying callback: ' . $error::class);

            return new CallbackResult(false, CallbackStatus::Failure, false, 'Error verifying callback: ' . $error->getMessage());
        }
    }

    /**
     * The first non-empty value among several spellings of a field.
     *
     * @param array<string, string> $fields
     */
    private static function resolve(array $fields, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $value = $fields[$key] ?? null;
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
