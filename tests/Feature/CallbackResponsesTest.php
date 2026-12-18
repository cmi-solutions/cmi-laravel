<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Laravel\Facades\CMI;
use CMI\Tests\Fixtures;

/**
 * config('cmi.callback_responses'): custom answers to CMI's callback, for the package's
 * callback route.
 */
final class CallbackResponsesTest extends TestCase
{
    public function testStandardAnswersByDefault(): void
    {
        self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        self::assertSame('APPROVED', $this->postRaw('/cmi/callback', Fixtures::declinedCallback())->getContent());
        self::assertSame('FAILURE', $this->postRaw('/cmi/callback', ['oid' => 'X', 'HASH' => 'forged'])->getContent());
    }

    public function testCustomAnswers(): void
    {
        config(['cmi.callback_responses' => ['success' => 'OK-PAID', 'declined' => 'OK-DECLINED', 'failure' => 'KO']]);

        self::assertSame('OK-PAID', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        self::assertSame('OK-DECLINED', $this->postRaw('/cmi/callback', Fixtures::declinedCallback())->getContent());
        self::assertSame('KO', $this->postRaw('/cmi/callback', ['oid' => 'X', 'HASH' => 'forged'])->getContent());
    }

    public function testCustomFailureAnswersARefusedOrderCheck(): void
    {
        config(['cmi.callback_responses.failure' => 'KO']);
        CMI::validateOrderUsing(static fn (): bool => false);

        self::assertSame('KO', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    public function testEmptySuccessAnswerKeepsTheStandardOne(): void
    {
        // An empty success answer keeps the standard one (ACTION=POSTAUTH / APPROVED).
        config(['cmi.callback_responses.success' => '', 'cmi.confirmation_mode' => 'manual']);

        self::assertSame('APPROVED', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
    }

    public function testOnlyOneAnswerChanged(): void
    {
        config(['cmi.callback_responses.declined' => 'ACK']);

        self::assertSame('ACTION=POSTAUTH', $this->postRaw('/cmi/callback', Fixtures::approvedCallback())->getContent());
        self::assertSame('ACK', $this->postRaw('/cmi/callback', Fixtures::declinedCallback())->getContent());
    }

    public function testAWrongTypeStillAnswersCmi(): void
    {
        config(['cmi.callback_responses.success' => ['ACTION=POSTAUTH']]);

        $response = $this->postRaw('/cmi/callback', Fixtures::approvedCallback());

        $response->assertStatus(500);
        self::assertSame('FAILURE', $response->getContent());
    }

    public function testCheckShowsCustomAnswers(): void
    {
        config(['cmi.callback_responses.declined' => 'ACK']);

        $this->artisan('cmi:check')->expectsOutputToContain('declined="ACK"')->assertSuccessful();
    }

    public function testCheckReportsAWrongType(): void
    {
        config(['cmi.callback_responses.failure' => 42]);

        $this->artisan('cmi:check')->expectsOutputToContain('cmi.callback_responses.failure must be a string or null')->assertFailed();
    }
}
