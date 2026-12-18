<?php

declare(strict_types=1);

namespace CMI\Tests\Unit;

use CMI\Exceptions\CMIValidationException;
use CMI\Standard\AccountType;
use CMI\Standard\CMIPaymentGateway;
use CMI\Standard\ConfirmationMode;
use CMI\Standard\Hash;
use CMI\Support\Log;
use CMI\Tests\Fixtures;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

final class GatewayTest extends TestCase
{
    protected function tearDown(): void
    {
        Log::setLogger(null);
    }

    // ------------------------------------------------------------------ configuration

    public function testValidConfig(): void
    {
        $gateway = Fixtures::gateway(['confirmationMode' => 'AUTO', 'accountType' => 'Offshore', 'storetype' => '3D_PAY_HOSTING']);

        self::assertSame(ConfirmationMode::Auto, $gateway->getConfirmationMode());
        self::assertSame(AccountType::Offshore, $gateway->getAccountType());
        self::assertSame('https://shop.example.ma/callback', $gateway->getCallbackUrl());
        self::assertSame('600200127', $gateway->getConfig()['clientId']);
        self::assertArrayNotHasKey('storeKey', $gateway->getConfig());
    }

    public function testDefaults(): void
    {
        $gateway = Fixtures::gateway(['callbackUrl' => null]);

        self::assertSame(ConfirmationMode::Manual, $gateway->getConfirmationMode());
        self::assertSame(AccountType::Inshore, $gateway->getAccountType());
        self::assertNull($gateway->getCallbackUrl());
    }

    public function testFromArrayAcceptsSnakeAndCamelCase(): void
    {
        $gateway = CMIPaymentGateway::fromArray([
            'store_key' => 'TEST1234',
            'CLIENT_ID' => 600200127,
            'gatewayUrl' => 'https://testpayment.cmi.co.ma/fim/est3Dgate',
            'storetype' => '3d_pay_hosting',
            'trantype' => 'PreAuth',
        ]);

        self::assertSame('600200127', $gateway->getConfig()['clientId']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidConfigs(): iterable
    {
        yield 'missing key' => [['storeKey' => null], 'Missing required config field: storeKey'];
        yield 'empty key' => [['storeKey' => ''], 'Missing required config field: storeKey'];
        yield 'client id' => [['clientId' => '60020A'], 'clientId must be numeric'];
        yield 'gateway url' => [['gatewayUrl' => 'testpayment.cmi.co.ma'], 'Invalid gatewayUrl'];
        yield 'plain http' => [['gatewayUrl' => 'http://testpayment.cmi.co.ma/fim/est3Dgate'], 'must use https://'];
        yield 'callback http' => [['callbackUrl' => 'http://shop.example.ma/cb'], 'callbackUrl must use https://'];
        yield 'store type' => [['storetype' => '4d'], 'Unsupported store type'];
        yield 'tran type' => [['trantype' => 'Sale'], 'Unsupported transaction type'];
        yield 'mode' => [['confirmationMode' => 'sometimes'], 'Unsupported confirmation mode'];
        yield 'account' => [['accountType' => 'abroad'], 'Unsupported account type'];
        yield 'unknown field' => [['storeKy' => 'x'], 'Unknown configuration field detected: "storeKy"'];
        yield 'duplicate field' => [['store_key' => 'x'], 'Duplicate configuration field detected'];
        // Wrong types from a config file or the environment get a clear error, not a TypeError.
        yield 'store key array' => [['storeKey' => ['x']], 'storeKey'];
        yield 'gateway url int' => [['gatewayUrl' => 443], 'gatewayUrl'];
        yield 'mode bool' => [['confirmationMode' => true], 'Unsupported confirmation mode'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfig(array $overrides, string $message): void
    {
        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage($message);
        Fixtures::gateway($overrides);
    }

    public function testMissingSettingInFromArray(): void
    {
        $config = Fixtures::CONFIG;
        unset($config['clientId']);

        $this->expectExceptionMessage('Missing required config field: clientId');
        CMIPaymentGateway::fromArray($config);
    }

    public function testHttpIsAllowedForLocalhost(): void
    {
        $gateway = Fixtures::gateway(['gatewayUrl' => 'http://localhost:8090/fim/est3Dgate', 'callbackUrl' => 'http://127.0.0.1:8000/cmi/callback']);

        self::assertSame('http://localhost:8090/fim/est3Dgate', $gateway->getGatewayUrl());
    }

    public function testStoreKeyNeverShows(): void
    {
        $gateway = Fixtures::gateway(['storeKey' => 'MY-VERY-SECRET-STORE-KEY']);

        self::assertStringNotContainsString('MY-VERY-SECRET', print_r($gateway, true));
        ob_start();
        var_dump($gateway);
        self::assertStringNotContainsString('MY-VERY-SECRET', (string) ob_get_clean());

        $this->expectException(LogicException::class);
        serialize($gateway);
    }

    public function testWarnsAboutAShortStoreKey(): void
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
        $property = new \ReflectionProperty(CMIPaymentGateway::class, 'warnedWeakKey');
        $property->setValue(null, false);

        Fixtures::gateway(); // "TEST1234": 8 characters
        Fixtures::gateway();

        self::assertCount(1, $logger->messages);
        self::assertStringContainsString('shorter than 16 characters', $logger->messages[0]);
        self::assertStringNotContainsString('TEST1234', $logger->messages[0]);
    }

    // ------------------------------------------------------------------ payment params

    public function testValidRequest(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'oid' => 'ORDER-1', 'rnd' => 'abc']);

        self::assertSame('ORDER-1', $params['oid']);
        self::assertSame('abc', $params['rnd']);
        self::assertSame('600200127', $params['clientId']);
        self::assertSame('PreAuth', $params['trantype']);
        self::assertSame('150.00', $params['amount']);
        self::assertSame('504', $params['currency']);
        self::assertSame('3d_pay_hosting', $params['storetype']);
        self::assertSame('fr', $params['lang']);
        self::assertSame('ver3', $params['hashAlgorithm']);
        self::assertSame('UTF-8', $params['encoding']);
        self::assertSame('https://shop.example.ma/callback', $params['callbackUrl']);
        self::assertSame('false', $params['AutoRedirect']);
        $unsigned = $params;
        unset($unsigned['hash']);
        self::assertSame(Hash::forRequest($unsigned, 'TEST1234'), $params['hash']);
    }

    public function testGeneratedOidAndRnd(): void
    {
        $params = Fixtures::gateway()->createPaymentParams(Fixtures::REQUEST);

        self::assertMatchesRegularExpression('/^ORD-\d{13}-[0-9A-F]{8}$/', $params['oid']);
        self::assertMatchesRegularExpression('/^[a-zA-Z]{20}$/', $params['rnd']);
        self::assertNotSame($params['rnd'], Fixtures::gateway()->createPaymentParams(Fixtures::REQUEST)['rnd']);
    }

    public function testAnOrderIdOfZeroIsKept(): void
    {
        self::assertSame('0', Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'oid' => '0'])['oid']);
    }

    public function testCaseInsensitiveFieldNames(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([
            'AMOUNT' => 10, 'Currency' => 'mad', 'billtoname' => 'Zoé Ölçer', 'EMAIL' => 'A@Example.MA',
            'OKURL' => 'https://s.ma/ok', 'failurl' => 'https://s.ma/ko', 'ShopUrl' => 'https://s.ma', 'LANG' => 'English',
        ]);

        self::assertSame('10.00', $params['amount']);
        self::assertSame('Zoe Olcer', $params['BillToName']);
        self::assertSame('a@example.ma', $params['email']);
        self::assertSame('en', $params['lang']);
        self::assertSame('https://s.ma/ok', $params['okUrl']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidRequests(): iterable
    {
        yield 'no amount' => [['amount' => null], 'Amount is required'];
        yield 'zero amount' => [['amount' => '0'], 'greater than 0'];
        yield 'zero amount as a number' => [['amount' => 0.0], 'greater than 0'];
        yield 'amount rounding to zero' => [['amount' => '0.004'], 'sent to CMI as "0.00"'];
        yield 'negative amount' => [['amount' => '-5'], 'greater than 0'];
        yield 'amount text' => [['amount' => '12abc'], 'Invalid amount format'];
        yield 'amount bool' => [['amount' => true], 'Invalid amount'];
        yield 'currency' => [['currency' => 'XXX'], 'Unsupported currency'];
        yield 'inshore foreign' => [['currency' => 'EUR'], 'Inshore accounts only accept MAD'];
        yield 'email' => [['email' => 'not-an-email'], 'Valid email is required'];
        yield 'ok url' => [['okUrl' => 'javascript:alert(1)'], 'Valid okUrl is required'];
        yield 'no shop url' => [['shopUrl' => ''], 'Valid shopUrl is required'];
        yield 'language' => [['lang' => 'xx'], 'Unsupported language'];
        yield 'phone field' => [['phone' => '0612345678'], "'phone' field is not supported"];
        yield 'tel' => [['tel' => 'call me'], 'Invalid phone number format'];
        yield 'oid' => [['oid' => str_repeat('A', 65)], 'oid cannot exceed 64 characters'];
        yield 'rnd' => [['rnd' => '   '], 'rnd must be a non-empty string'];
        yield 'hash algorithm' => [['hashAlgorithm' => 'ver2'], "hashAlgorithm must be 'ver3'"];
        yield 'encoding' => [['encoding' => 'ISO-8859-1'], "encoding must be 'UTF-8'"];
        yield 'auto redirect' => [['AutoRedirect' => 'yes'], 'AutoRedirect must be a boolean'];
        yield 'session timeout' => [['sessiontimeout' => 20], 'between 30 and 2700'];
        yield 'city' => [['BillToCity' => str_repeat('a', 65)], 'BillToCity cannot exceed 64 characters'];
        yield 'amountCur alone' => [['amountCur' => '15'], 'amountCur and symbolCur must be provided together'];
        yield 'symbolCur MAD' => [['amountCur' => '15', 'symbolCur' => 'MAD'], 'symbolCur should not be MAD'];
        yield 'duplicate' => [['AMOUNT' => '20'], 'Duplicate field detected'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequests(array $overrides, string $message): void
    {
        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage($message);
        Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, ...$overrides]);
    }

    public function testOffshoreRules(): void
    {
        $gateway = Fixtures::gateway(['accountType' => 'offshore']);

        self::assertSame('978', $gateway->createPaymentParams([...Fixtures::REQUEST, 'currency' => 'EUR'])['currency']);

        $this->expectExceptionMessage('Offshore accounts cannot use MAD');
        $gateway->createPaymentParams(Fixtures::REQUEST);
    }

    public function testForeignCurrencyDisplay(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'amountCur' => '13.999', 'symbolCur' => '840']);

        self::assertSame('14.00', $params['amountCur']);
        self::assertSame('USD', $params['symbolCur']);
    }

    public function testFlagsArePostedAsCmiExpects(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([
            ...Fixtures::REQUEST, 'AutoRedirect' => true, 'redirectGet' => true, 'sessiontimeout' => 600,
        ]);

        self::assertSame('true', $params['AutoRedirect']);
        self::assertSame('true', $params['redirectGet']);
        self::assertSame('600', $params['sessiontimeout']);
    }

    public function testCallbackResponseFalseTurnsTheCallbackOff(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'CallbackResponse' => false]);

        self::assertArrayNotHasKey('callbackUrl', $params);
        self::assertSame('false', $params['CallbackResponse']);
    }

    public function testOptionalAndCustomFields(): void
    {
        $params = Fixtures::gateway()->createPaymentParams([
            ...Fixtures::REQUEST,
            'tel' => ' 0612345678 ',
            'description' => 'Commande <b>"spéciale"</b>',
            'BillToStreet1' => 'Rue d\'Agadir, 12',
            'id1' => 'SKU-1', 'qty1' => 2, 'price1' => 75.0,
            'hash' => 'forged',
            'note' => str_repeat('x', 300),
            'ignored' => null,
        ]);

        self::assertSame('0612345678', $params['tel']);
        self::assertSame('Commande bspéciale/b', $params['description']);
        self::assertSame('Rue dAgadir 12', $params['BillToStreet1']);
        self::assertSame('2', $params['qty1']);
        self::assertSame('75', $params['price1']);
        self::assertSame(255, strlen($params['note']));
        self::assertArrayNotHasKey('ignored', $params);
        self::assertNotSame('forged', $params['hash']);
    }

    // ------------------------------------------------------------------ form

    public function testFormPostsToTheGatewayAndSubmitsItself(): void
    {
        $gateway = Fixtures::gateway();
        $html = $gateway->generatePaymentForm($gateway->createPaymentParams([...Fixtures::REQUEST, 'oid' => 'ORDER-1']));

        self::assertStringContainsString('<form method="POST" action="https://testpayment.cmi.co.ma/fim/est3Dgate" name="paymentForm" id="paymentForm">', $html);
        self::assertStringContainsString('<input type="hidden" name="oid" value="ORDER-1" />', $html);
        self::assertStringContainsString("HTMLFormElement.prototype.submit.call(document.forms.namedItem('paymentForm'));", $html);
        self::assertStringNotContainsString('__INPUTS__', $html);
        self::assertStringNotContainsString('nonce=', $html);
    }

    public function testFormValuesAreEscapedAndPlaceholdersNotReplaced(): void
    {
        $html = Fixtures::gateway()->generatePaymentForm(['a"><script>' => '__ACTION__ & "x" <y>', 'b' => "'"], 'n"once');

        self::assertStringContainsString('name="a&quot;&gt;&lt;script&gt;" value="__ACTION__ &amp; &quot;x&quot; &lt;y&gt;"', $html);
        self::assertStringContainsString('value="&#39;"', $html);
        self::assertStringContainsString('<style nonce="n&quot;once">', $html);
        self::assertStringContainsString('<script nonce="n&quot;once">', $html);
    }

    public function testInputsOnly(): void
    {
        self::assertSame(
            ['<input type="hidden" name="a" value="&lt;b&gt;" />', '<input type="hidden" name="flag" value="true" />'],
            Fixtures::gateway()->generatePaymentInputs(['a' => '<b>', 'flag' => true]),
        );
    }

    /** Any amount greater than 0 is accepted, down to one cent. */
    public function testSmallAmountsAreAccepted(): void
    {
        foreach (['0.01' => '0.01', '0.5' => '0.50', '0.99' => '0.99', '0.005' => '0.01'] as $given => $posted) {
            $params = Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'amount' => $given]);
            self::assertSame($posted, $params['amount'], $given);
        }
        self::assertSame('0.25', Fixtures::gateway()->createPaymentParams([...Fixtures::REQUEST, 'amount' => 0.25])['amount']);
    }
}
