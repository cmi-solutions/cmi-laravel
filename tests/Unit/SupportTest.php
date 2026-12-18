<?php

declare(strict_types=1);

namespace CMI\Tests\Unit;

use CMI\Exceptions\CMIValidationException;
use CMI\Support\Amount;
use CMI\Support\Currency;
use CMI\Support\Values;
use CMI\Support\SecretString;
use CMI\Support\Validation;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    /** @return iterable<array{int|float|string, string}> */
    public static function amounts(): iterable
    {
        yield ['220', '220.00'];
        yield ['0220.5', '220.50'];
        yield ['.5', '0.50'];
        yield ['125.3333', '125.33'];
        yield [10.235, '10.24'];
        yield ['220.555', '220.56'];
        yield ['1.001', '1.00'];
        yield ['99.999', '100.00'];
        yield ['0.004', '0.00'];
        yield [0.1 + 0.2, '0.30'];
        yield ['123456789012345678.995', '123456789012345679.00'];
        yield ['-1.005', '-1.01'];
        yield ['-0.001', '0.00'];
        yield [150, '150.00'];
        yield [' 150.5 ', '150.50'];
    }

    #[DataProvider('amounts')]
    public function testFormatAmount(int|float|string $value, string $expected): void
    {
        self::assertSame($expected, Amount::format($value));
    }

    /** @return iterable<array{int|float|string}> */
    public static function badAmounts(): iterable
    {
        foreach (['', '.', '1.2.3', '1e5', 'abc', '1,5', 1e21, INF, NAN] as $bad) {
            yield [$bad];
        }
    }

    #[DataProvider('badAmounts')]
    public function testFormatAmountRejects(int|float|string $bad): void
    {
        $this->expectException(CMIValidationException::class);
        Amount::format($bad);
    }

    public function testAmountHelpers(): void
    {
        self::assertTrue(Amount::equals('150', 150.0));
        self::assertTrue(Amount::equals('150.00', '150.0'));
        self::assertFalse(Amount::equals('150.01', '150'));
        self::assertFalse(Amount::equals('abc', '0'));
        self::assertSame('91.96', Amount::fromCents('9196'));
        self::assertSame('100.00', Amount::fromCents(' 10000 '));
        self::assertSame('0.05', Amount::fromCents('5'));
        self::assertNull(Amount::fromCents(''));
        self::assertNull(Amount::fromCents('12.5'));
        self::assertNull(Amount::fromCents(null));
        self::assertSame('10.25', Amount::parse('10.25'));
        self::assertSame('10.25', Amount::parse('10.25abc'));
        self::assertSame('0', Amount::parse('abc'));
        self::assertSame('0', Amount::parse(null));
        self::assertSame('0.5', Amount::parse('.5'));
        self::assertSame('1000', Amount::parse('1e3'));
    }

    /** @return iterable<array{float, string}> */
    public static function numbers(): iterable
    {
        yield [1.0, '1'];
        yield [-0.0, '0'];
        yield [1.5, '1.5'];
        yield [0.1 + 0.2, '0.30000000000000004'];
        yield [1e21, '1e+21'];
        yield [1.5e22, '1.5e+22'];
        yield [1e-7, '1e-7'];
        yield [0.000015, '0.000015'];
        yield [123456789.125, '123456789.125'];
        yield [1e16, '10000000000000000'];
        yield [INF, 'Infinity'];
        yield [NAN, 'NaN'];
        yield [-2.5e-8, '-2.5e-8'];
        yield [0.1 * 3, '0.30000000000000004'];
    }

    #[DataProvider('numbers')]
    public function testNumberToString(float $number, string $expected): void
    {
        self::assertSame($expected, Values::numberToString($number));
    }

    public function testJsHelpers(): void
    {
        self::assertSame('true', Values::string(true));
        self::assertSame('', Values::string(null));
        self::assertSame('1,,a', Values::string([1, null, 'a']));
        self::assertSame('last', Values::fieldString(['first', 'last']));
        self::assertSame('', Values::fieldString([]));
        self::assertSame('x', Values::trim("  x \u{FEFF}"));
        self::assertSame('x', Values::trim("\u{00A0}x\u{3000}"));
        self::assertTrue(Values::truthy('0'));
        self::assertFalse(Values::truthy(''));
        self::assertFalse(Values::truthy(0));
        self::assertSame(10.0, Values::toNumber(' 10 '));
        self::assertSame(0.0, Values::toNumber(''));
        self::assertSame(255.0, Values::toNumber('0xff'));
        self::assertNan(Values::toNumber('10abc'));
        self::assertNan(Values::toNumber(null));
    }

    public function testUrls(): void
    {
        self::assertTrue(Validation::isSecureOrLocalUrl('https://shop.example.ma/cmi/callback'));
        self::assertTrue(Validation::isSecureOrLocalUrl('http://localhost:8000/x'));
        self::assertTrue(Validation::isSecureOrLocalUrl('http://shop.localhost/x'));
        self::assertTrue(Validation::isSecureOrLocalUrl('http://127.0.0.1/x'));
        self::assertTrue(Validation::isSecureOrLocalUrl('http://[::1]:8000/x'));
        self::assertFalse(Validation::isSecureOrLocalUrl('http://shop.example.ma/x'));
        self::assertFalse(Validation::isSecureOrLocalUrl('https://'));
        self::assertFalse(Validation::isSecureOrLocalUrl('https://exa mple.ma'));
        self::assertFalse(Validation::isSecureOrLocalUrl('ftp://example.ma'));
        self::assertTrue(Validation::isValidRedirectUrl('myapp://payment/success'));
        self::assertFalse(Validation::isValidRedirectUrl('javascript:alert(1)'));
        self::assertFalse(Validation::isValidRedirectUrl('JavaScript:alert(1)'));
        self::assertFalse(Validation::isValidRedirectUrl('data:text/html,x'));
        self::assertFalse(Validation::isValidRedirectUrl('/relative/path'));
    }

    public function testPhonesAndEmails(): void
    {
        self::assertTrue(Validation::isPhoneNumber('+212 6 12-34-56-78'));
        self::assertTrue(Validation::isPhoneNumber('0522 (12) 34 56'));
        self::assertFalse(Validation::isPhoneNumber('(0522) 12 34 56'));
        self::assertFalse(Validation::isPhoneNumber('12345'));
        self::assertFalse(Validation::isPhoneNumber('06123x5678'));
        self::assertFalse(Validation::isPhoneNumber('++212612345678'));
        self::assertTrue(Validation::isValidEmail('first.last+tag@shop.example.ma'));
        self::assertFalse(Validation::isValidEmail('first..last@example.ma'));
        self::assertFalse(Validation::isValidEmail("a@example.ma\n"));
    }

    public function testCurrenciesAndLanguages(): void
    {
        self::assertSame('504', Currency::numeric('mad'));
        self::assertSame('MAD', Currency::code('504'));
        self::assertSame('MAD', Currency::code(504));
        self::assertSame('036', Currency::numeric('AUD'));
        self::assertNull(Currency::code('XXX'));
        self::assertSame('ar', Currency::language('Arabic'));
        self::assertSame('fr', Currency::language(' FR '));
        self::assertNull(Currency::language('xx'));
    }

    public function testSecretStringNeverShows(): void
    {
        $secret = new SecretString('S3cret-Key-Value!');

        self::assertSame('********', (string) $secret);
        self::assertSame('"********"', json_encode($secret));
        self::assertStringNotContainsString('S3cret', print_r($secret, true));
        self::assertStringNotContainsString('S3cret', var_export($secret, true));
        ob_start();
        var_dump($secret);
        self::assertStringNotContainsString('S3cret', (string) ob_get_clean());
        self::assertTrue($secret->equals('S3cret-Key-Value!'));
        self::assertFalse($secret->equals('S3cret-Key-Value'));
        self::assertSame(17, $secret->length());

        $this->expectException(LogicException::class);
        serialize($secret);
    }

    public function testSecretStringRefusesAnEmptyValue(): void
    {
        $this->expectException(CMIValidationException::class);
        new SecretString('');
    }
}
