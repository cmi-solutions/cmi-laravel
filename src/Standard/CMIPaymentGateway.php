<?php

declare(strict_types=1);

namespace CMI\Standard;

use CMI\Support\Log;
use CMI\Support\SecretString;
use LogicException;
use SensitiveParameter;

/**
 * CMI payment gateway, Standard kit: the customer pays on CMI's hosted payment page.
 *
 * 1. Build the signed parameters: createPaymentParams().
 * 2. Answer the browser with the auto-submitting form: generatePaymentForm().
 * 3. The customer pays on CMI's page (3-D Secure included).
 * 4. CMI posts the result to your callbackUrl, server to server: verify it with verifyCallback()
 *    or a CallbackHandler (the Laravel package's callback route does it for you), and answer CMI.
 * 5. CMI sends the customer back to your okUrl or failUrl.
 *
 * The store key is a secret: whoever has it can forge a "paid" callback. It is kept in a
 * SecretString, never logged, and masked in dumps; the gateway cannot be serialized.
 */
final class CMIPaymentGateway
{
    /**
     * Below this length a warning is logged: CMI's ver3 hash is unsalted, so a short store key
     * can be guessed offline from any one payment form.
     */
    public const MIN_STORE_KEY_LENGTH = 16;

    private static bool $warnedWeakKey = false;

    private readonly SecretString $storeKey;
    private readonly string $clientId;
    private readonly string $gatewayUrl;
    private readonly string $storetype;
    private readonly string $trantype;
    private readonly ?string $callbackUrl;
    private readonly ConfirmationMode $confirmationMode;
    private readonly AccountType $accountType;
    private readonly PaymentBuilder $builder;
    private readonly CallbackVerifier $verifier;

    /**
     * Arguments are checked here (not by PHP's types), so a wrong value from a config file or an
     * environment variable gets a clear CMIValidationException rather than a TypeError.
     *
     * @param mixed $storeKey         (string) Secret key from CMI. Read it from a server-side environment variable.
     * @param mixed $clientId         (string|int) Merchant ID from CMI (digits only)
     * @param mixed $gatewayUrl       (string) CMI gateway URL, https:// only (plain http only for localhost)
     * @param mixed $storetype        (string) 3d_pay_hosting, 3d, pay_hosting... (case-insensitive)
     * @param mixed $trantype         (string) PreAuth, Auth... (case-insensitive)
     * @param mixed $callbackUrl      (string|null) Where CMI posts the result, https:// only. Without it, confirm
     *                                payments in CMI's back office.
     * @param mixed $confirmationMode (ConfirmationMode|string|null) "auto": approved payments are captured
     *                                (ACTION=POSTAUTH). "manual" (default): they stay pre-authorized (APPROVED).
     * @param mixed $accountType      (AccountType|string|null) "inshore" (default, MAD) or "offshore" (foreign currency)
     */
    public function __construct(
        #[SensitiveParameter] mixed $storeKey,
        mixed $clientId,
        mixed $gatewayUrl,
        mixed $storetype,
        mixed $trantype,
        mixed $callbackUrl = null,
        mixed $confirmationMode = null,
        mixed $accountType = null,
    ) {
        [$key, $client, $url, $storeType, $tranType, $callback] = Validator::validateConfig(
            $storeKey,
            $clientId,
            $gatewayUrl,
            $storetype,
            $trantype,
            $callbackUrl,
        );
        $this->confirmationMode = Validator::confirmationMode($confirmationMode);
        $this->accountType = Validator::accountType($accountType);
        $this->storeKey = new SecretString($key);
        self::warnIfWeakStoreKey($this->storeKey);

        $this->clientId = $client;
        $this->gatewayUrl = $url;
        $this->storetype = $storeType;
        $this->trantype = $tranType;
        $this->callbackUrl = $callback;
        $this->builder = new PaymentBuilder($client, $this->storeKey, $storeType, $tranType, $this->accountType, $callback);
        $this->verifier = new CallbackVerifier($this->storeKey, $this->confirmationMode);
    }

    /**
     * Create a gateway from an array (a config file, a parsed JSON...). Keys are matched
     * case-insensitively and with or without "_", so storeKey and store_key both work.
     * Unknown or duplicate keys are rejected, so a typo fails at startup.
     *
     * @param array<array-key, mixed> $config
     */
    public static function fromArray(#[SensitiveParameter] array $config): self
    {
        $settings = Validator::normalizeConfig($config);
        // A missing setting gets the same clear message as an empty one.
        $settings += ['storeKey' => null, 'clientId' => null, 'gatewayUrl' => null, 'storetype' => null, 'trantype' => null];

        return new self(...$settings);
    }

    // ------------------------------------------------------------------ payment page

    /**
     * Build the parameters to post to CMI, hash included.
     *
     * Field names are CMI's (amount, currency, BillToName, email, okUrl, failUrl, shopUrl, oid,
     * lang...), compared case-insensitively. Other fields (id1, qty1, price1...) are posted as
     * they are and included in the hash.
     *
     * @param  array<array-key, mixed> $request
     * @return array<string, string>   exactly what is posted to CMI, every value as text
     *
     * @throws \CMI\Exceptions\CMIValidationException when a field is missing or invalid
     */
    public function createPaymentParams(array $request): array
    {
        return $this->builder->build($request);
    }

    /**
     * The HTML page that posts $params to CMI by itself (with a "Continue" button when
     * JavaScript is off). Pass your CSP nonce under a strict Content-Security-Policy.
     *
     * @param array<array-key, mixed> $params
     */
    public function generatePaymentForm(array $params, ?string $nonce = null): string
    {
        return PaymentForm::render($this->gatewayUrl, $params, $nonce);
    }

    /**
     * Only the escaped hidden <input> elements, to build your own form.
     *
     * @param  array<array-key, mixed> $params
     * @return list<string>
     */
    public function generatePaymentInputs(array $params): array
    {
        return PaymentForm::inputs($params);
    }

    // ------------------------------------------------------------------ callback

    /**
     * Verify a callback (or okUrl/failUrl request) from CMI: check its HASH and read it.
     *
     * $params are the posted form fields as received (use FormBody::parse() on the raw body:
     * $_POST renames fields such as EXTRA.TRXDATE).
     *
     * @param array<array-key, mixed> $params
     */
    public function verifyCallback(array $params): CallbackResult
    {
        return $this->verifier->verify($params);
    }

    /**
     * A CallbackHandler for this gateway.
     *
     * @param (callable(CallbackResult): (bool|OrderCheck))|null $validateOrder see CallbackHandler and OrderCheck
     * @param (callable(CallbackResult): mixed)|null $onSuccess
     * @param (callable(CallbackResult): mixed)|null $onFailure
     */
    public function createCallbackHandler(
        ?callable $validateOrder = null,
        ?callable $onSuccess = null,
        ?callable $onFailure = null,
        string $successResponse = '',
        string $failureResponse = 'FAILURE',
        string $declinedResponse = 'APPROVED',
        bool $supportGetMethod = false,
    ): CallbackHandler {
        return new CallbackHandler(
            $this,
            $validateOrder,
            $onSuccess,
            $onFailure,
            $successResponse,
            $failureResponse,
            $declinedResponse,
            $supportGetMethod,
        );
    }

    // ------------------------------------------------------------------ settings

    public function getConfirmationMode(): ConfirmationMode
    {
        return $this->confirmationMode;
    }

    public function getAccountType(): AccountType
    {
        return $this->accountType;
    }

    public function getGatewayUrl(): string
    {
        return $this->gatewayUrl;
    }

    public function getCallbackUrl(): ?string
    {
        return $this->callbackUrl;
    }

    /**
     * The settings, without the store key.
     *
     * @return array{clientId: string, gatewayUrl: string, storetype: string, trantype: string, callbackUrl: string|null, confirmationMode: string, accountType: string}
     */
    public function getConfig(): array
    {
        return [
            'clientId' => $this->clientId,
            'gatewayUrl' => $this->gatewayUrl,
            'storetype' => $this->storetype,
            'trantype' => $this->trantype,
            'callbackUrl' => $this->callbackUrl,
            'confirmationMode' => $this->confirmationMode->value,
            'accountType' => $this->accountType->value,
        ];
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [...$this->getConfig(), 'storeKey' => SecretString::MASK];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('CMIPaymentGateway cannot be serialized: it holds the CMI store key.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('CMIPaymentGateway cannot be unserialized.');
    }

    private static function warnIfWeakStoreKey(SecretString $storeKey): void
    {
        if (self::$warnedWeakKey || $storeKey->length() >= self::MIN_STORE_KEY_LENGTH) {
            return;
        }
        self::$warnedWeakKey = true;
        Log::warning(sprintf(
            'CMI store key is shorter than %d characters. The hash in every payment form can be used to guess a short '
            . 'key offline: set a long random store key in the CMI back office.',
            self::MIN_STORE_KEY_LENGTH,
        ));
    }
}
