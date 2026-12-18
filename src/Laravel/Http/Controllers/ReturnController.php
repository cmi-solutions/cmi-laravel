<?php

declare(strict_types=1);

namespace CMI\Laravel\Http\Controllers;

use CMI\Laravel\CmiManager;
use CMI\Laravel\Events\CustomerReturned;
use CMI\Support\Log;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Throwable;

/**
 * The customer's return from CMI's payment page (routes cmi.return.ok and cmi.return.fail).
 *
 * CMI posts the customer's browser back to the shop, cross-site: a route in the "web" group would
 * refuse it (CSRF) and would not see the session cookie (SameSite). These routes check CMI's
 * signature, dispatch CustomerReturned, then redirect (303) to your own page with a plain GET,
 * where the session works again: config('cmi.return.ok_url') / ('fail_url'), plus ?oid=...
 */
final class ReturnController
{
    public function __construct(
        private readonly CmiManager $cmi,
        private readonly Dispatcher $events,
        private readonly Repository $config,
        private readonly UrlGenerator $url,
    ) {
    }

    public function ok(Request $request): RedirectResponse
    {
        return $this->handle($request, true);
    }

    public function fail(Request $request): RedirectResponse
    {
        return $this->handle($request, false);
    }

    private function handle(Request $request, bool $ok): RedirectResponse
    {
        $orderId = null;
        try {
            $result = $this->cmi->verify($request);
            if ($result->verified) {
                $orderId = $result->orderId();
                $this->events->dispatch(new CustomerReturned($result, $ok));
            }
        } catch (Throwable $error) { // the customer must always land on a page
            Log::error('CMI: customer return error: ' . $error::class);
        }

        $target = $this->config->get($ok ? 'cmi.return.ok_url' : 'cmi.return.fail_url', '/');
        $url = $this->url->to(is_string($target) && $target !== '' ? $target : '/');
        if ($orderId !== null && $orderId !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query(['oid' => $orderId]);
        }

        return new RedirectResponse($url, 303, ['Cache-Control' => 'no-store']);
    }
}
