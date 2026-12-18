<?php

declare(strict_types=1);

namespace CMI\Laravel\Facades;

use CMI\Laravel\CmiManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \CMI\Standard\CMIPaymentGateway gateway()
 * @method static \CMI\Api\CMIApiClient api()
 * @method static \CMI\Testing\FakeCmiApi fakeApi(\CMI\Testing\FakeCmiApi|null $fake = null)
 * @method static array<string, string> paymentParams(array<array-key, mixed> $order)
 * @method static \Illuminate\Http\Response redirect(array<array-key, mixed> $order, string|null $nonce = null)
 * @method static \Illuminate\Http\Response redirectWithParams(array<string, string> $params, string|null $nonce = null)
 * @method static \CMI\Standard\CallbackResult verify(\Illuminate\Http\Request|array<array-key, mixed> $input)
 * @method static void validateOrderUsing(callable|string|null $callback)
 * @method static \CMI\Standard\CallbackHandler callbackHandler()
 * @method static \CMI\Api\CMITransactionResult postAuth(string $orderId, int|float|string|\Stringable|null $amount = null)
 * @method static \CMI\Api\CMITransactionResult refund(string $orderId, int|float|string|\Stringable|null $amount = null, string|null $currency = null)
 * @method static \CMI\Api\CMITransactionResult void(string $orderId)
 * @method static \CMI\Api\CMIOrderStatusResult orderStatus(string $orderId)
 * @method static \CMI\Api\CMIOrderHistoryResult orderHistory(string $orderId)
 * @method static void flush()
 *
 * @see CmiManager
 */
final class CMI extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return CmiManager::class;
    }
}
