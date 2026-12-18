<?php

declare(strict_types=1);

namespace CMI\Standard;

use Closure;
use CMI\Support\Log;
use Throwable;

/**
 * Framework-agnostic handling of CMI's callback.
 *
 * It verifies the HASH, runs validateOrder before CMI is answered, works out the answer CMI
 * expects, and runs onSuccess / onFailure. With Laravel, the package's callback route does
 * all of this for you (see CMI\Laravel\Http\Controllers\CallbackController).
 *
 * Record the payment IN validateOrder, not in onSuccess: validateOrder runs before CMI is told to
 * capture, so a payment is never captured without being recorded. onSuccess runs after the
 * answer (for e-mails and other side effects) and its errors cannot change the answer anymore.
 *
 * The HASH proves the data comes from CMI, but a valid callback can be REPLAYED: in
 * validateOrder, lock the order row, check that it exists and has this amount, record the payment
 * and return OrderCheck::Accepted; for a payment you recorded before, return
 * OrderCheck::AlreadyPaid (see OrderCheck).
 */
final class CallbackHandler
{
    private ?Closure $validateOrder;
    private ?Closure $onSuccess;
    private ?Closure $onFailure;
    private bool $warnedNoValidateOrder = false;

    /**
     * @param (callable(CallbackResult): (bool|OrderCheck))|null $validateOrder Runs before CMI is answered, for authentic
     *                                                                   approved payments: check the order and record the
     *                                                                   payment. Return OrderCheck::Accepted (or true),
     *                                                                   OrderCheck::AlreadyPaid, or OrderCheck::Refused;
     *                                                                   anything else (or an exception) answers FAILURE,
     *                                                                   so CMI does not capture.
     * @param (callable(CallbackResult): mixed)|null $onSuccess     Runs after the answer for approved payments
     * @param (callable(CallbackResult): mixed)|null $onFailure     Runs after the answer for every other callback
     */
    public function __construct(
        private readonly CMIPaymentGateway $gateway,
        ?callable $validateOrder = null,
        ?callable $onSuccess = null,
        ?callable $onFailure = null,
        private readonly string $successResponse = '',
        private readonly string $failureResponse = 'FAILURE',
        private readonly string $declinedResponse = 'APPROVED',
        private readonly bool $supportGetMethod = false,
    ) {
        $this->validateOrder = $validateOrder === null ? null : $validateOrder(...);
        $this->onSuccess = $onSuccess === null ? null : $onSuccess(...);
        $this->onFailure = $onFailure === null ? null : $onFailure(...);
        if ($supportGetMethod) {
            Log::warning(
                "CMI: 'supportGetMethod' is enabled. Callback parameters (payment data included) will be accepted from "
                . 'URL query strings: make sure your access logs and CDN do not keep them.',
            );
        }
    }

    /** Whether callback parameters may be read from the query string of a GET request. */
    public function supportsGetMethod(): bool
    {
        return $this->supportGetMethod;
    }

    // ------------------------------------------------------------------ answers

    /**
     * The answer CMI expects for this result (as in CMI's reference callback.php):
     *
     * - approved payment: ACTION=POSTAUTH or APPROVED (confirmation mode), or successResponse
     * - authentic decline: APPROVED (acknowledgement), or declinedResponse
     * - invalid hash, technical error or rejected order: FAILURE, or failureResponse
     */
    public function getResponse(CallbackResult $result): CallbackAnswer
    {
        if ($result->success) {
            return new CallbackAnswer(200, $this->successResponse !== '' ? $this->successResponse : $result->status->value);
        }
        if ($result->status === CallbackStatus::Declined && $result->verified) {
            return new CallbackAnswer(200, $this->declinedResponse);
        }

        return new CallbackAnswer(200, $this->failureResponse);
    }

    /** The answer sent when handling the callback threw unexpectedly. */
    public function errorResponse(): CallbackAnswer
    {
        return new CallbackAnswer(500, $this->failureResponse);
    }

    // ------------------------------------------------------------------ public API

    /**
     * Verify the callback and work out the answer for CMI, without running onSuccess /
     * onFailure. Send the answer first, then call notify(), so a slow hook cannot delay CMI's
     * answer.
     *
     * @param  array<array-key, mixed>                   $params the posted form fields
     * @return array{0: CallbackResult, 1: CallbackAnswer}
     */
    public function evaluate(array $params): array
    {
        $result = $this->verifyAndValidate($params);

        return [$result, $this->getResponse($result)];
    }

    /**
     * Run onSuccess or onFailure. Their exceptions are logged and never propagate. Nothing runs
     * for a payment the order check had already recorded (OrderCheck::AlreadyPaid).
     */
    public function notify(CallbackResult $result): void
    {
        if ($result->alreadyRecorded) {
            Log::debug(sprintf('CMI: payment for order %s was already recorded: no hook runs again.', $result->orderId() ?? '?'));

            return;
        }
        $hook = $result->success ? $this->onSuccess : $this->onFailure;
        if ($hook === null) {
            return;
        }
        try {
            $hook($result);
        } catch (Throwable $error) { // the answer to CMI must not depend on user code
            Log::error(sprintf(
                'CMI: callback hook error for order %s (%s; CMI answer not affected): %s: %s',
                $result->orderId() ?? '?',
                $result->success ? 'approved payment' : 'failed payment',
                $error::class,
                $error->getMessage(),
            ));
        }
    }

    /**
     * Verify, check the order and run the hooks; return the result.
     * Answer CMI with $handler->getResponse($result) afterwards.
     *
     * @param array<array-key, mixed> $params
     */
    public function handle(array $params): CallbackResult
    {
        [$result] = $this->evaluate($params);
        $this->notify($result);

        return $result;
    }

    // ------------------------------------------------------------------ order check

    /** @param array<array-key, mixed> $params */
    private function verifyAndValidate(array $params): CallbackResult
    {
        $result = $this->gateway->verifyCallback($params);
        if (!$result->success) {
            return $result;
        }
        if ($this->validateOrder === null) {
            $this->warnWithoutValidateOrder();

            return $result;
        }

        $outcome = OrderCheck::Refused;
        $reason = 'validateOrder refused the payment';
        try {
            $outcome = OrderCheck::of(($this->validateOrder)($result));
        } catch (Throwable $error) { // a failing check refuses the payment
            $reason = sprintf('validateOrder threw %s: %s', $error::class, $error->getMessage());
            Log::error('CMI: order validation error: ' . $reason);
        }
        if ($outcome === OrderCheck::Accepted) {
            return $result;
        }
        if ($outcome === OrderCheck::AlreadyPaid) {
            return new CallbackResult(
                success: true,
                status: $result->status,
                verified: $result->verified,
                message: 'Payment already recorded',
                orderData: $result->orderData,
                alreadyRecorded: true,
            );
        }

        return new CallbackResult(
            success: false,
            status: CallbackStatus::Failure,
            verified: $result->verified,
            message: "Order validation failed ({$reason})",
            orderData: $result->orderData,
            errorCode: $result->errorCode,
            errorMessage: $result->errorMessage,
        );
    }

    private function warnWithoutValidateOrder(): void
    {
        if ($this->warnedNoValidateOrder) {
            return;
        }
        $this->warnedNoValidateOrder = true;
        $mode = $this->gateway->getConfirmationMode();
        $effect = $mode === ConfirmationMode::Auto
            ? 'Payments are captured'
            : 'Payments are approved (and onSuccess runs for every replayed callback)';
        Log::warning(sprintf(
            "CMI: confirmation mode is '%s' but no validateOrder was given. %s without checking that the order exists, "
            . 'matches the amount and was not already paid. Pass validateOrder to check the order before CMI is answered.',
            $mode->value,
            $effect,
        ));
    }
}
