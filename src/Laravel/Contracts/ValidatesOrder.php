<?php

declare(strict_types=1);

namespace CMI\Laravel\Contracts;

use CMI\Standard\CallbackResult;
use CMI\Standard\OrderCheck;

/**
 * Your order check, run BEFORE CMI is answered, for every authentic approved payment. It is where
 * the payment is recorded: CMI is told to capture only after it returns, so a payment is never
 * captured without being recorded in your database.
 *
 * Lock the order row, check it, record the payment, all in one transaction:
 *
 *     public function validate(CallbackResult $result): OrderCheck
 *     {
 *         return DB::transaction(function () use ($result): OrderCheck {
 *             $order = Order::where('reference', $result->orderId())->lockForUpdate()->first();
 *             if ($order === null || !$result->orderData->amountEquals($order->total)) {
 *                 return OrderCheck::Refused;
 *             }
 *             if ($order->status === 'paid') {
 *                 // The same payment again: answer CMI as the first time, no second event.
 *                 return $order->cmi_transaction_id === $result->orderData->transactionId
 *                     ? OrderCheck::AlreadyPaid
 *                     : OrderCheck::Refused;
 *             }
 *             if ($order->status !== 'pending_payment') {
 *                 return OrderCheck::Refused;
 *             }
 *             $order->update(['status' => 'paid', 'cmi_transaction_id' => $result->orderData->transactionId]);
 *
 *             return OrderCheck::Accepted;
 *         });
 *     }
 *
 * Refused, false, or an exception answers FAILURE, so CMI does not capture the payment. true is
 * the same as Accepted. Register the class in config/cmi.php ('validate_order'); it is resolved
 * from the container, so its constructor can receive your services. PaymentSucceeded is sent
 * after the answer, for side effects such as the confirmation e-mail.
 */
interface ValidatesOrder
{
    public function validate(CallbackResult $result): bool|OrderCheck;
}
