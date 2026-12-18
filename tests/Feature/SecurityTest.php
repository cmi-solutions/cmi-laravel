<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Exceptions\CMIValidationException;
use CMI\Laravel\Contracts\ValidatesOrder;
use CMI\Laravel\Events\PaymentFailed;
use CMI\Laravel\Events\PaymentSucceeded;
use CMI\Laravel\Facades\CMI;
use CMI\Standard\CallbackResult;
use CMI\Standard\OrderCheck;
use CMI\Support\Log;
use CMI\Tests\Fixtures;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Regressions for the pre-publication security audit:
 *
 * - H1: the URLs signed for CMI never come from the request's Host header;
 * - M1: the order check records the payment before CMI is answered, and a payment already
 *   recorded is answered like the first time without a second event;
 *
 * Without an order check, approved payments are still accepted (with a warning): some merchants
 * have no order to check.
 */
final class SecurityTest extends TestCase
{
    /** @var list<string> */
    private array $logged = [];

    protected function defineRoutes($router): void
    {
        $router->get('/pay', static fn () => response()->json(CMI::paymentParams([
            'oid' => 'A1', 'amount' => '10.00', 'email' => 'client@example.ma', 'BillToName' => 'Test',
        ])));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        Log::setLogger(new class ($test) extends AbstractLogger {
            public function __construct(private readonly SecurityTest $test)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->test->record((string) $level . ': ' . $message);
            }
        });
    }

    public function record(string $line): void
    {
        $this->logged[] = $line;
    }

    // ------------------------------------------------------------------ H1

    public function testSignedUrlsIgnoreTheHostHeader(): void
    {
        config(['app.url' => 'https://shop.example.ma']);

        foreach (['https://evil.example/pay', 'https://shop.example.ma/pay', 'https://other.example/pay'] as $url) {
            $params = $this->get($url)->assertOk()->json();
            self::assertSame('https://shop.example.ma/cmi/callback', $params['callbackUrl'], $url);
            self::assertSame('https://shop.example.ma/cmi/ok', $params['okUrl'], $url);
            self::assertSame('https://shop.example.ma/cmi/fail', $params['failUrl'], $url);
            self::assertSame('https://shop.example.ma', $params['shopUrl'], $url);
        }
    }

    public function testSignedUrlsKeepTheAppUrlPath(): void
    {
        config(['app.url' => 'https://example.ma/boutique/']);

        $params = CMI::paymentParams(['amount' => '10.00', 'email' => 'client@example.ma', 'BillToName' => 'Test']);

        self::assertSame('https://example.ma/boutique/cmi/callback', $params['callbackUrl']);
        self::assertSame('https://example.ma/boutique/cmi/ok', $params['okUrl']);
        self::assertSame('https://example.ma/boutique', $params['shopUrl']);
    }

    #[DefineEnvironment('routesOnTheirOwnDomain')]
    public function testRoutesOnTheirOwnDomain(): void
    {
        self::assertSame('https://pay.example.ma/cmi/callback', CMI::gateway()->getCallbackUrl());
    }

    public function testAppUrlIsRequired(): void
    {
        config(['app.url' => '']);

        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('APP_URL');
        CMI::gateway();
    }

    public function testProductionRefusesAnHttpCallbackUrl(): void
    {
        config(['cmi.environment' => 'production', 'app.url' => 'http://localhost']);

        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('must be a public https:// URL in production');
        CMI::gateway();
    }

    public function testExplicitCallbackUrlWins(): void
    {
        config(['cmi.callback_url' => 'https://hooks.example.ma/cmi']);

        self::assertSame('https://hooks.example.ma/cmi', CMI::gateway()->getCallbackUrl());
    }

    // ------------------------------------------------------------------ M1

    public function testOrderCheckRecordsBeforeTheAnswerEvenWhenTheListenerFails(): void
    {
        $recorded = [];
        CMI::validateOrderUsing(static function (CallbackResult $result) use (&$recorded): OrderCheck {
            $recorded[] = $result->orderId();

            return OrderCheck::Accepted;
        });
        Event::listen(PaymentSucceeded::class, static fn () => throw new \RuntimeException('mail server down'));

        $response = $this->postRaw('/cmi/callback', Fixtures::approvedCallback()); // the test kernel terminates the request

        self::assertSame('ACTION=POSTAUTH', $response->getContent());
        self::assertSame(['123ABC'], $recorded);
        $errors = array_values(array_filter($this->logged, static fn (string $l): bool => str_starts_with($l, 'error:')));
        self::assertCount(1, $errors, implode("\n", $this->logged));
        self::assertStringContainsString('order 123ABC', $errors[0]);
        self::assertStringContainsString('mail server down', $errors[0]);
    }

    public function testAlreadyPaidIsAnsweredLikeTheFirstTimeWithoutASecondEvent(): void
    {
        $paid = false;
        CMI::validateOrderUsing(static function () use (&$paid): OrderCheck {
            if ($paid) {
                return OrderCheck::AlreadyPaid;
            }
            $paid = true;

            return OrderCheck::Accepted;
        });
        $succeeded = 0;
        $failed = 0;
        Event::listen(PaymentSucceeded::class, static function () use (&$succeeded): void {
            $succeeded++;
        });
        Event::listen(PaymentFailed::class, static function () use (&$failed): void {
            $failed++;
        });

        foreach ([1, 2, 3] as $attempt) {
            self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent(), "attempt {$attempt}");
        }

        self::assertSame(1, $succeeded);
        self::assertSame(0, $failed);
    }

    public function testAlreadyPaidInManualModeAnswersApproved(): void
    {
        config(['cmi.confirmation_mode' => 'manual']);
        CMI::flush();
        CMI::validateOrderUsing(static fn (): OrderCheck => OrderCheck::AlreadyPaid);

        self::assertSame('APPROVED', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    public function testRefusedOrderCheckAnswersFailure(): void
    {
        Event::fake();
        CMI::validateOrderUsing(static fn (): OrderCheck => OrderCheck::Refused);

        self::assertSame('FAILURE', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertDispatched(PaymentFailed::class);
    }

    public function testOrderCheckClassCanReturnAnOutcome(): void
    {
        config(['cmi.validate_order' => AlreadyPaidCheck::class]);
        Event::fake();

        self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function testOnlyTrueOrAnOutcomeAccepts(): void
    {
        foreach ([1, 'yes', null, []] as $answer) {
            CMI::validateOrderUsing(static fn () => $answer);
            self::assertSame('FAILURE', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        }
    }

    // ------------------------------------------------------------------ no order check

    /**
     * A merchant may have no order to check (a donation page, a payment link): without an order
     * check, authentic approved payments are accepted on both platforms, with a warning.
     */
    public function testApprovedPaymentsAreAcceptedWithoutAnOrderCheckInProduction(): void
    {
        config(['cmi.environment' => 'production', 'app.url' => 'https://shop.example.ma']);
        CMI::flush();
        Event::fake();

        self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        Event::assertDispatched(PaymentSucceeded::class);
        self::assertNotEmpty(array_filter($this->logged, static fn (string $l): bool => str_starts_with($l, 'warning:')
            && str_contains($l, 'no validateOrder')));
    }

    public function testApprovedPaymentsAreAcceptedWithoutAnOrderCheckOnTheTestPlatform(): void
    {
        self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    public function testCheckCommandOnlyWarnsWithoutAnOrderCheckInProduction(): void
    {
        config(['cmi.environment' => 'production', 'app.url' => 'https://shop.example.ma']);

        $this->artisan('cmi:check')
            ->expectsOutputToContain('No order check')
            ->expectsOutputToContain('The payment page settings are valid.')
            ->assertSuccessful();
    }

    public function testCheckCommandFailsInProductionWithAnHttpAppUrl(): void
    {
        config(['cmi.environment' => 'production', 'app.url' => 'http://localhost', 'cmi.validate_order' => AlreadyPaidCheck::class]);

        $this->artisan('cmi:check')->expectsOutputToContain('must be a public https:// URL in production')->assertFailed();
    }

    /** @param \Illuminate\Foundation\Application $app */
    protected function routesOnTheirOwnDomain($app): void
    {
        $app['config']->set('cmi.routes.domain', 'pay.example.ma');
        $app['config']->set('app.url', 'https://example.ma');
    }
}

final class AlreadyPaidCheck implements ValidatesOrder
{
    public function validate(CallbackResult $result): OrderCheck
    {
        return OrderCheck::AlreadyPaid;
    }
}
