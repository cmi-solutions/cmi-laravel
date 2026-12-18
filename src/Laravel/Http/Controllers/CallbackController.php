<?php

declare(strict_types=1);

namespace CMI\Laravel\Http\Controllers;

use CMI\Laravel\CmiManager;
use CMI\Laravel\Http\RequestFields;
use CMI\Standard\CallbackAnswer;
use CMI\Support\Log;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * CMI's server-to-server callback (route cmi.callback).
 *
 * It verifies the HASH, runs your order check, answers CMI (ACTION=POSTAUTH, APPROVED or
 * FAILURE), and dispatches PaymentSucceeded / PaymentFailed once the answer has been sent, so
 * a slow listener can never delay CMI's answer.
 */
final class CallbackController
{
    public function __invoke(Request $request, CmiManager $cmi, Application $app): Response
    {
        $handler = null;
        $result = null;
        try {
            $handler = $cmi->callbackHandler();
            if ($request->isMethod('GET') && !$handler->supportsGetMethod()) {
                return new Response('', 405, ['Allow' => 'POST']);
            }
            [$result, $answer] = $handler->evaluate(RequestFields::from($request));
        } catch (Throwable $error) { // CMI must always get an answer
            Log::error('CMI: callback handler error: ' . $error::class);
            $answer = $handler?->errorResponse() ?? new CallbackAnswer(500, 'FAILURE');
        }

        if ($handler !== null && $result !== null) {
            // Once only: an application that serves several requests (tests, workers) keeps its
            // terminating callbacks and runs them all again at each request's end.
            $pending = $result;
            $app->terminating(static function () use ($handler, &$pending): void {
                if ($pending !== null) {
                    $finished = $pending;
                    $pending = null;
                    $handler->notify($finished);
                }
            });
        }

        return new Response($answer->body, $answer->status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
