<?php

declare(strict_types=1);

namespace CMI\Tests\Unit;

use CMI\Exceptions\CMIValidationException;
use CMI\Standard\CallbackStatus;
use CMI\Standard\Hash;
use CMI\Standard\Sanitizer;
use CMI\Tests\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parity with CMI's reference PHP scripts (PackageIntegrationEcomCmi_V2.0/2.Scripts/PHP).
 */
final class PhpParityTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, string}> */
    public static function requestCases(): iterable
    {
        foreach (Fixtures::parity()['request_cases'] as $case) {
            yield $case['name'] => [$case['request'], $case['phpHash']];
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function callbackCases(): iterable
    {
        foreach (Fixtures::parity()['callback_cases'] as $case) {
            yield $case['name'] => [$case['fields'], $case['phpAnswer']];
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function accentCases(): iterable
    {
        foreach (Fixtures::parity()['accent_cases'] as $raw => $expected) {
            yield $raw => [(string) $raw, $expected];
        }
    }

    /** @param array<string, string> $request */
    #[DataProvider('requestCases')]
    public function testPaymentRequestHashMatchesPhp(array $request, string $phpHash): void
    {
        $params = Fixtures::gateway()->createPaymentParams($request);

        self::assertSame($phpHash, $params['hash']);
    }

    public function testPostsExactlyTheValuesItHashes(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([...Fixtures::parity()['request_cases'][0]['request'], 'note' => '  hello  ']);

        self::assertSame('hello', $params['note']);
        $posted = $params;
        unset($posted['hash']);
        self::assertSame($params['hash'], Hash::forRequest($posted, 'TEST1234'));
    }

    /** @param array<string, string> $fields */
    #[DataProvider('callbackCases')]
    public function testCallbackAnswerMatchesPhp(array $fields, string $phpAnswer): void
    {
        $gateway = Fixtures::gateway(['confirmationMode' => 'auto']);
        $result = $gateway->verifyCallback($fields);

        self::assertTrue($result->verified);
        self::assertSame($phpAnswer, $gateway->createCallbackHandler()->getResponse($result)->body);
    }

    public function testTamperedCallbackAnswersFailure(): void
    {
        $gateway = Fixtures::gateway(['confirmationMode' => 'auto']);
        $result = $gateway->verifyCallback([...Fixtures::approvedCallback(), 'amount' => '1.00']);

        self::assertFalse($result->verified);
        self::assertSame('FAILURE', $gateway->createCallbackHandler()->getResponse($result)->body);
    }

    public function testAuthenticDeclineIsDeclinedNeverApproved(): void
    {
        $result = Fixtures::gateway(['confirmationMode' => 'auto'])->verifyCallback(Fixtures::declinedCallback());

        self::assertFalse($result->success);
        self::assertSame(CallbackStatus::Declined, $result->status);
    }

    public function testProcReturnCode0IsADecline(): void
    {
        $fields = Fixtures::sign([...Fixtures::approvedCallback(), 'ProcReturnCode' => '0']);

        self::assertSame(CallbackStatus::Declined, Fixtures::gateway()->verifyCallback($fields)->status);
    }

    #[DataProvider('accentCases')]
    public function testStrWithoutAccents(string $raw, string $expected): void
    {
        self::assertSame($expected, Sanitizer::removeAccents($raw));
    }

    public function testDocumentRuleOfTheCmiGuide(): void
    {
        self::assertSame('document.abc', Sanitizer::applyDocumentRule('document abc'));
        self::assertSame('document.bc', Sanitizer::applyDocumentRule('documentabc'));
        self::assertSame('document.bc', Sanitizer::applyDocumentRule('document.bc'));
        self::assertSame('DOCUMENT.abc', Sanitizer::applyDocumentRule('DOCUMENT abc'));
        self::assertSame(
            Hash::forRequest(['description' => 'Achat documentation'], 'K'),
            Hash::forRequest(['description' => 'Achat document.tion'], 'K'),
        );
    }

    public function testDocumentRuleReplacesOneCharacterNotOneByte(): void
    {
        self::assertSame('document.x', Sanitizer::applyDocumentRule('documentéx'));
    }

    /** @return iterable<array{string}> */
    public static function moroccanPhones(): iterable
    {
        yield ['0612345678'];
        yield ['0522123456'];
        yield ['0021201020304'];
        yield ['+212612345678'];
        yield ['06 12 34 56 78'];
    }

    #[DataProvider('moroccanPhones')]
    public function testAcceptsMoroccanPhoneNumbers(string $tel): void
    {
        $params = Fixtures::gateway()->createPaymentParams([...Fixtures::parity()['request_cases'][0]['request'], 'tel' => $tel]);

        self::assertSame($tel, $params['tel']);
    }

    public function testRejectsABillToNameWithNoCharacterCmiAccepts(): void
    {
        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('BillToName');

        Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'BillToName' => 'محمد العلوي']);
    }

    public function testDropsAnOptionalBillingFieldTheCleaningLeavesEmpty(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'BillToCity' => 'الرباط']);

        self::assertArrayNotHasKey('BillToCity', $params);
    }
}
