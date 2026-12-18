<?php

declare(strict_types=1);

namespace CMI\Laravel\Console;

use CMI\Exceptions\CMIException;
use CMI\Laravel\CmiManager;
use CMI\Standard\ConfirmationMode;
use CMI\Support\Validation;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * php artisan cmi:check — checks config/cmi.php without contacting CMI.
 */
final class CheckCommand extends Command
{
    protected $signature = 'cmi:check';

    protected $description = 'Check the CMI configuration (nothing is sent to CMI)';

    public function handle(CmiManager $cmi, Repository $config): int
    {
        $ok = true;
        try {
            $gateway = $cmi->gateway();
        } catch (CMIException $error) {
            $this->error('Payment page: ' . $error->getMessage());

            return self::FAILURE;
        }

        $settings = $gateway->getConfig();
        $this->table(['Setting', 'Value'], [
            ['Platform', is_string($environment = $config->get('cmi.environment')) && $environment !== '' ? $environment : 'test'],
            ['Gateway URL', $settings['gatewayUrl']],
            ['Client ID', $settings['clientId']],
            ['Store key', '******** (hidden)'],
            ['Store type / transaction', $settings['storetype'] . ' / ' . $settings['trantype']],
            ['Confirmation mode', $settings['confirmationMode']],
            ['Account type', $settings['accountType']],
            ['Callback URL', $settings['callbackUrl'] ?? '(none)'],
        ]);

        try {
            $cmi->callbackHandler();
            $custom = array_filter((array) $config->get('cmi.callback_responses', []), static fn (mixed $v): bool => $v !== null);
            if ($custom !== []) {
                $this->warn('Custom answers to CMI\'s callback (keep them only if CMI asked you to): '
                    . implode(', ', array_map(static fn (string $k, mixed $v): string => $k . '="' . (is_string($v) ? $v : '') . '"', array_keys($custom), $custom)));
            }
        } catch (CMIException $error) {
            $this->error('Callback: ' . $error->getMessage());
            $ok = false;
        }

        $callback = $settings['callbackUrl'];
        if ($callback === null) {
            $this->warn('No callback URL: CMI will not notify your shop. Confirm payments in CMI\'s back office, or enable the routes.');
        } elseif (!str_starts_with($callback, 'https://')) {
            $this->warn('The callback URL is local: CMI cannot reach it. Use a public https URL (CMI_CALLBACK_URL or APP_URL).');
        }

        if (!$cmi->hasOrderCheck()) {
            $this->warn('No order check: every authentic approved callback is accepted'
                . ($gateway->getConfirmationMode() === ConfirmationMode::Auto ? ' (and captured)' : '')
                . ' without checking an order, and a replayed callback sends PaymentSucceeded again. If you have orders, '
                . 'register a check with the \'validate_order\' setting or CMI::validateOrderUsing().');
        }

        if ($config->get('cmi.api.username') && $config->get('cmi.api.password')) {
            try {
                $api = $cmi->api();
                $this->info('API kit: configured (' . $api->getApiUrl() . ').');
            } catch (CMIException $error) {
                $this->error('API kit: ' . $error->getMessage());
                $ok = false;
            }
        } else {
            $this->line('API kit: not configured (CMI_API_USERNAME / CMI_API_PASSWORD): capture, refund and status checks are off.');
        }

        if (!Validation::isSecureOrLocalUrl($settings['gatewayUrl'])) {
            $ok = false;
        }

        if ($ok) {
            $this->info('The payment page settings are valid.');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
