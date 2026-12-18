<?php

declare(strict_types=1);

namespace CMI\Tests\Unit;

use CMI\Standard\CallbackResult;
use CMI\Standard\CallbackStatus;
use CMI\Standard\FormBody;
use CMI\Support\Log;
use CMI\Tests\Fixtures;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

final class CallbackTest extends TestCase
{
    protected function tearDown(): void
    {
        Log::setLogger(null);
    }

    // ------------------------------------------------------------------ verification

    public function testManualModeAnswersApproved(): void
    {
        $result = Fixtures::gateway()->verifyCallback(Fixtures::approvedCallback());

        self::assertTrue($result->success);
        self::assertTrue($result->verified);
        self::assertSame(CallbackStatus::Approved, $result->status);
    }

    public function testAutoModeAnswersPostAuth(): void
    {
        $result = Fixtures::gateway(['confirmationMode' => 'auto'])->verifyCallback(Fixtures::approvedCallback());

        self::assertSame(CallbackStatus::PostAuth, $result->status);
    }

    public function testWrongStoreKey(): void
    {
        $result = Fixtures::gateway(['storeKey' => 'ANOTHER-KEY-1234'])->verifyCallback(Fixtures::approvedCallback());

        self::assertFalse($result->verified);
        self::assertSame(CallbackStatus::Failure, $result->status);
    }

    public function testMissingOrEmptyHash(): void
    {
        $fields = Fixtures::approvedCallback();
        unset($fields['HASH']);
        self::assertSame('Hash not found in callback', Fixtures::gateway()->verifyCallback($fields)->message);
        self::assertFalse(Fixtures::gateway()->verifyCallback([...$fields, 'HASH' => ''])->verified);
    }

    public function testLowerCaseHashField(): void
    {
        $fields = Fixtures::approvedCallback();
        $hash = $fields['HASH'];
        unset($fields['HASH']);

        self::assertTrue(Fixtures::gateway()->verifyCallback([...$fields, 'hash' => $hash])->verified);
    }

    public function testOrderDataOnSuccess(): void
    {
        $data = Fixtures::gateway()->verifyCallback(Fixtures::approvedCallback())->orderData;

        self::assertNotNull($data);
        self::assertSame('10.25', $data->amount);
        self::assertTrue($data->amountEquals('10.250'));
        self::assertTrue($data->amountEquals(10.25));
        self::assertFalse($data->amountEquals('10.24'));
        self::assertSame('00', $data->returnCode);
        self::assertNotNull($data->orderId);
        self::assertNotNull($data->transactionId);
        self::assertNotNull($data->authCode);
        self::assertNotNull($data->cardBrand);
        self::assertNotNull($data->transactionDate);

        ob_start();
        var_dump($data);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString('maskedPan', $dump);
        self::assertStringNotContainsString('clientIp', $dump);
    }

    public function testOrderDataOnDecline(): void
    {
        $result = Fixtures::gateway()->verifyCallback(Fixtures::declinedCallback());

        self::assertSame(CallbackStatus::Declined, $result->status);
        self::assertSame('99', $result->errorCode);
        self::assertNotNull($result->orderData);
        self::assertNull($result->orderData->authCode);
    }

    public function testRepeatedFieldsKeepTheLastValue(): void
    {
        $fields = Fixtures::sign([...Fixtures::approvedCallback(), 'oid' => 'B']);
        $fields['oid'] = ['A', 'B'];

        $result = Fixtures::gateway()->verifyCallback($fields);

        self::assertTrue($result->verified);
        self::assertSame('B', $result->orderId());
    }

    public function testUnparseableAmountIsZero(): void
    {
        $result = Fixtures::gateway()->verifyCallback(Fixtures::sign([...Fixtures::approvedCallback(), 'amount' => 'abc']));

        self::assertSame('0', $result->orderData?->amount);
    }

    public function testRawBodyKeepsDottedNamesAndSpaces(): void
    {
        $fields = Fixtures::sign([...Fixtures::approvedCallback(), 'BillToName' => '  Ishak  Zail ']);
        $body = http_build_query($fields);
        parse_str($body, $phpPost); // what $_POST would hold

        self::assertArrayHasKey('EXTRA_TRXDATE', $phpPost);
        $parsed = FormBody::parse($body);
        self::assertSame($fields, $parsed);
        self::assertTrue(Fixtures::gateway()->verifyCallback($parsed)->verified);
        self::assertSame(['a' => '2', 'b' => '', 'c d' => 'e+f'], FormBody::parse('a=1&b&&c+d=e%2Bf&a=2'));
    }

    public function testNeverThrows(): void
    {
        $result = Fixtures::gateway()->verifyCallback(['HASH' => 'x', 'object' => new \stdClass()]);

        self::assertFalse($result->verified);
        self::assertSame(CallbackStatus::Failure, $result->status);
    }

    // ------------------------------------------------------------------ handler

    public function testAnswers(): void
    {
        $handler = Fixtures::gateway(['confirmationMode' => 'auto'])->createCallbackHandler(validateOrder: static fn (): bool => true);

        self::assertSame('ACTION=POSTAUTH', $handler->evaluate(Fixtures::approvedCallback())[1]->body);
        self::assertSame('APPROVED', $handler->evaluate(Fixtures::declinedCallback())[1]->body);
        self::assertSame('FAILURE', $handler->evaluate(['HASH' => 'forged'])[1]->body);
        self::assertSame(500, $handler->errorResponse()->status);
    }

    public function testCustomAnswers(): void
    {
        $handler = Fixtures::gateway()->createCallbackHandler(
            successResponse: 'OK',
            failureResponse: 'KO',
            declinedResponse: 'SEEN',
        );

        self::assertSame('OK', $handler->evaluate(Fixtures::approvedCallback())[1]->body);
        self::assertSame('SEEN', $handler->evaluate(Fixtures::declinedCallback())[1]->body);
        self::assertSame('KO', $handler->evaluate([])[1]->body);
    }

    public function testValidateOrderMustReturnTrue(): void
    {
        foreach ([false, 1, 'yes', null] as $answer) {
            $handler = Fixtures::gateway(['confirmationMode' => 'auto'])->createCallbackHandler(validateOrder: static fn () => $answer);
            [$result, $reply] = $handler->evaluate(Fixtures::approvedCallback());

            self::assertSame('FAILURE', $reply->body);
            self::assertSame(CallbackStatus::Failure, $result->status);
            self::assertTrue($result->verified);
        }
    }

    public function testValidateOrderThatThrowsRefusesThePayment(): void
    {
        $handler = Fixtures::gateway(['confirmationMode' => 'auto'])->createCallbackHandler(
            validateOrder: static fn (): bool => throw new RuntimeException('database down'),
        );
        [$result, $reply] = $handler->evaluate(Fixtures::approvedCallback());

        self::assertSame('FAILURE', $reply->body);
        self::assertStringContainsString('database down', $result->message);
    }

    public function testValidateOrderIsNotCalledForFailures(): void
    {
        $calls = 0;
        $handler = Fixtures::gateway()->createCallbackHandler(validateOrder: static function () use (&$calls): bool {
            $calls++;

            return true;
        });
        $handler->evaluate(Fixtures::declinedCallback());
        $handler->evaluate(['HASH' => 'forged']);

        self::assertSame(0, $calls);
    }

    public function testHooksRunAfterTheAnswerAndTheirErrorsNeverChangeIt(): void
    {
        $order = [];
        $handler = Fixtures::gateway(['confirmationMode' => 'auto'])->createCallbackHandler(
            validateOrder: static fn (CallbackResult $r): bool => $r->orderData?->amountEquals('10.25') === true,
            onSuccess: static function () use (&$order): void {
                $order[] = 'onSuccess';

                throw new RuntimeException('listener bug');
            },
            onFailure: static function () use (&$order): void {
                $order[] = 'onFailure';
            },
        );

        [$result, $reply] = $handler->evaluate(Fixtures::approvedCallback());
        $order[] = 'answer:' . $reply->body;
        $handler->notify($result);
        $handler->handle(Fixtures::declinedCallback());

        self::assertSame(['answer:ACTION=POSTAUTH', 'onSuccess', 'onFailure'], $order);
    }

    public function testWarnsOnceWithoutValidateOrder(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        Log::setLogger($logger);
        $handler = Fixtures::gateway(['confirmationMode' => 'auto'])->createCallbackHandler();
        $handler->evaluate(Fixtures::approvedCallback());
        $handler->evaluate(Fixtures::approvedCallback());

        self::assertCount(1, $logger->messages);
        self::assertStringContainsString('no validateOrder', $logger->messages[0]);
        self::assertStringContainsString('Payments are captured', $logger->messages[0]);
    }

    public function testAlreadyPaidAnswersLikeAcceptedWithoutRunningOnSuccess(): void
    {
        $calls = 0;
        $handler = Fixtures::gateway(['confirmationMode' => 'auto'])->createCallbackHandler(
            validateOrder: static fn (): \CMI\Standard\OrderCheck => \CMI\Standard\OrderCheck::AlreadyPaid,
            onSuccess: static function () use (&$calls): void {
                $calls++;
            },
        );

        [$result, $answer] = $handler->evaluate(Fixtures::approvedCallback());
        $handler->notify($result);

        self::assertTrue($result->success);
        self::assertTrue($result->alreadyRecorded);
        self::assertSame('ACTION=POSTAUTH', $answer->body);
        self::assertSame(0, $calls);
    }

    public function testOrderCheckOutcomes(): void
    {
        self::assertSame(\CMI\Standard\OrderCheck::Accepted, \CMI\Standard\OrderCheck::of(true));
        self::assertSame(\CMI\Standard\OrderCheck::AlreadyPaid, \CMI\Standard\OrderCheck::of(\CMI\Standard\OrderCheck::AlreadyPaid));
        foreach ([false, null, 1, 'true', []] as $other) {
            self::assertSame(\CMI\Standard\OrderCheck::Refused, \CMI\Standard\OrderCheck::of($other));
        }
    }
}
