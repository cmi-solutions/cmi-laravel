<?php

declare(strict_types=1);

namespace CMI\Laravel\Console;

use CMI\Exceptions\CMIException;
use CMI\Laravel\CmiManager;
use Illuminate\Console\Command;

/**
 * php artisan cmi:status ORDER-123
 */
final class OrderStatusCommand extends Command
{
    protected $signature = 'cmi:status {order : The order id sent to CMI (oid)}';

    protected $description = "Show an order's status at CMI (API kit)";

    public function handle(CmiManager $cmi): int
    {
        $order = $this->argument('order');
        $orderId = is_string($order) ? $order : '';
        try {
            $result = $cmi->orderStatus($orderId);
        } catch (CMIException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if (!$result->found || $result->transaction === null) {
            $this->warn(sprintf(
                'CMI did not find order %s: %s (%s)',
                $orderId,
                $result->message ?? $result->response,
                $result->procReturnCode,
            ));

            return self::FAILURE;
        }

        $t = $result->transaction;
        $this->table(['', ''], [
            ['Order', $result->orderId ?? $orderId],
            ['Status', $t->status->value . ' (' . $t->statusCode . ($t->chargeType !== '' ? ', ' . $t->chargeType : '') . ')'],
            ['Can ship', $t->shipmentPossible ? 'yes' : 'no'],
            ['Query again later', $t->transient ? 'yes' : 'no'],
            ['Authorized amount', $t->originalAmount ?? '-'],
            ['Captured amount', $t->capturedAmount ?? '-'],
            ['Authorized at', $t->authorizedAt ?? '-'],
            ['Captured at', $t->capturedAt ?? '-'],
            ['Transaction id', $t->transId ?? '-'],
            ['Auth code', $t->authCode ?? '-'],
        ]);

        return self::SUCCESS;
    }
}
