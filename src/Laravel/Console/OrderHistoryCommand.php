<?php

declare(strict_types=1);

namespace CMI\Laravel\Console;

use CMI\Exceptions\CMIException;
use CMI\Laravel\CmiManager;
use Illuminate\Console\Command;

/**
 * php artisan cmi:history ORDER-123
 */
final class OrderHistoryCommand extends Command
{
    protected $signature = 'cmi:history {order : The order id sent to CMI (oid)}';

    protected $description = 'List every transaction of an order at CMI (API kit)';

    public function handle(CmiManager $cmi): int
    {
        $order = $this->argument('order');
        $orderId = is_string($order) ? $order : '';
        try {
            $result = $cmi->orderHistory($orderId);
        } catch (CMIException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if (!$result->found) {
            $this->warn(sprintf(
                'CMI did not find order %s: %s (%s)',
                $orderId,
                $result->message ?? $result->response,
                $result->procReturnCode,
            ));

            return self::FAILURE;
        }

        $rows = [];
        foreach ($result->transactions as $index => $t) {
            $rows[] = [
                $index + 1,
                $t->status->value,
                $t->statusCode . '/' . $t->chargeType,
                $t->originalAmount ?? '-',
                $t->capturedAmount ?? '-',
                $t->authorizedAt ?? '-',
                $t->capturedAt ?? '-',
                $t->voidedAt ?? '-',
                $t->transId ?? '-',
            ];
        }
        $this->table(['#', 'Status', 'Code', 'Authorized', 'Captured', 'Authorized at', 'Captured at', 'Voided at', 'Transaction id'], $rows);

        return self::SUCCESS;
    }
}
