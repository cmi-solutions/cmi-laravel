<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Laravel\Contracts\ValidatesOrder;
use CMI\Laravel\Events\PaymentFailed;
use CMI\Laravel\Events\PaymentSucceeded;
use CMI\Laravel\Facades\CMI;
use CMI\Standard\CallbackResult;
use CMI\Standard\CallbackStatus;
use CMI\Tests\Fixtures;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

final class CallbackRouteTest extends TestCase
{
    public function testApprovedCallbackIsCapturedAndRecordedAfterTheAnswer(): void
    {
        Event::fake();

        $response = $this->postRaw('/cmi/callback', Fixtures::approvedCallback());

        $response->assertOk();
        self::assertSame('ACTION=POSTAUTH', $response->getContent());
        self::assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        Event::assertDispatched(PaymentSucceeded::class, static fn (PaymentSucceeded $e): bool => $e->result->orderId() === '123ABC'
            && $e->result->orderData?->amount === '10.25'
            && $e->result->verified);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function testManualModeAnswersApproved(): void
    {
        config(['cmi.confirmation_mode' => 'manual']);

        self::assertSame('APPROVED', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    /**
     * Every callback signed by CMI's reference PHP gets the answer that PHP gave, through the
     * whole Laravel stack (global middleware included).
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('parityCallbacks')]
    public function testPhpParityThroughTheRoute(array $fields, string $phpAnswer): void
    {
        self::assertSame($phpAnswer, $this->postRaw('/cmi/callback', $fields)->getContent());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function parityCallbacks(): iterable
    {
        foreach (Fixtures::parity()['callback_cases'] as $case) {
            yield $case['name'] => [$case['fields'], $case['phpAnswer']];
        }
    }

    /**
     * Without a raw body (fields given as parameters), TrimStrings and ConvertEmptyStringsToNull
     * would change the values: the package tells them to skip its routes.
     */
    public function testValuesSurviveLaravelsInputMiddleware(): void
    {
        $fields = Fixtures::sign([...Fixtures::approvedCallback(), 'BillToName' => '  Ishak Zail  ', 'ErrMsg' => '']);

        self::assertSame('ACTION=POSTAUTH', $this->post('/cmi/callback', $fields)->getContent());
    }

    public function testDeclineIsAnsweredApprovedAndReportedAsFailure(): void
    {
        Event::fake();

        self::assertSame('APPROVED', $this->postRaw('/cmi/callback', Fixtures::declinedCallback())->getContent());
        Event::assertDispatched(PaymentFailed::class, static fn (PaymentFailed $e): bool => $e->isDecline());
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function testForgedCallbackIsRefused(): void
    {
        Event::fake();
        $fields = [...Fixtures::approvedCallback(), 'amount' => '1.00'];

        self::assertSame('FAILURE', $this->postRaw('/cmi/callback', $fields)->getContent());
        Event::assertDispatched(PaymentFailed::class, static fn (PaymentFailed $e): bool => !$e->result->verified && !$e->isDecline());
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function testOrderCheckClosureCanRefuse(): void
    {
        Event::fake();
        $seen = null;
        CMI::validateOrderUsing(static function (CallbackResult $result) use (&$seen): bool {
            $seen = $result->orderId();

            return false;
        });

        self::assertSame('FAILURE', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        self::assertSame('123ABC', $seen);
        Event::assertDispatched(PaymentFailed::class, static fn (PaymentFailed $e): bool => $e->result->verified
            && $e->result->status === CallbackStatus::Failure);
    }

    public function testOrderCheckClassFromConfig(): void
    {
        config(['cmi.validate_order' => AmountCheck::class]);
        AmountCheck::$expected = '10.25';
        self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());

        CMI::flush();
        AmountCheck::$expected = '99.00';
        self::assertSame('FAILURE', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    public function testOrderCheckThatThrowsStillAnswersCmi(): void
    {
        CMI::validateOrderUsing(static fn (): bool => throw new \RuntimeException('database down'));

        self::assertSame('FAILURE', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    public function testGetIsRefusedByDefault(): void
    {
        $this->get('/cmi/callback?' . http_build_query(Fixtures::approvedCallback()))->assertStatus(405);
    }

    public function testMissingConfigurationStillAnswersCmi(): void
    {
        config(['cmi.store_key' => null]);

        $response = $this->postRaw('/cmi/callback', Fixtures::approvedCallback());

        $response->assertStatus(500);
        self::assertSame('FAILURE', $response->getContent());
    }
}

final class AmountCheck implements ValidatesOrder
{
    public static string $expected = '';

    public function validate(CallbackResult $result): bool
    {
        return $result->orderData?->amount === self::$expected;
    }
}
