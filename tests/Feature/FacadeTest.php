<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Api\CMIApiClient;
use CMI\Api\OrderStatus;
use CMI\Exceptions\CMIApiException;
use CMI\Exceptions\CMIValidationException;
use CMI\Laravel\CmiManager;
use CMI\Laravel\Facades\CMI;
use CMI\Standard\CMIPaymentGateway;
use CMI\Standard\Hash;
use CMI\Testing\FakeCmiApi;
use CMI\Tests\Fixtures;
use Illuminate\Support\Facades\Route;

final class FacadeTest extends TestCase
{
    public function testRedirectBuildsTheSignedAutoPostingForm(): void
    {
        $response = CMI::redirect(['oid' => 'ORDER-42', 'amount' => 150, 'email' => 'customer@example.com', 'BillToName' => 'Ishak Zail']);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $html = (string) $response->getContent();
        self::assertStringContainsString('action="https://testpayment.cmi.co.ma/fim/est3Dgate"', $html);
        self::assertStringContainsString('name="okUrl" value="http://localhost/cmi/ok"', $html);
        self::assertStringContainsString('name="failUrl" value="http://localhost/cmi/fail"', $html);
        self::assertStringContainsString('name="callbackUrl" value="http://localhost/cmi/callback"', $html);
        self::assertStringContainsString('name="amount" value="150.00"', $html);
    }

    public function testPaymentParamsAreSignedWithTheStoreKey(): void
    {
        $params = CMI::paymentParams(['oid' => 'ORDER-42', 'amount' => '99.9', 'email' => 'customer@example.com', 'BillToName' => 'Ishak']);

        self::assertSame('504', $params['currency']);
        self::assertSame('fr', $params['lang']);
        self::assertSame('http://localhost', $params['shopUrl']);
        $unsigned = $params;
        unset($unsigned['hash']);
        self::assertSame(Hash::forRequest($unsigned, 'TEST1234'), $params['hash']);
    }

    public function testCallerValuesWinOverDefaults(): void
    {
        $params = CMI::paymentParams([
            'oid' => 'ORDER-42', 'amount' => '10', 'email' => 'customer@example.com', 'BillToName' => 'Ishak',
            'okurl' => 'https://shop.example.ma/thanks', 'lang' => 'ar',
        ]);

        self::assertSame('ar', $params['lang']);
        $okUrls = array_filter($params, static fn (string $key): bool => strtolower($key) === 'okurl', ARRAY_FILTER_USE_KEY);
        self::assertSame(['https://shop.example.ma/thanks'], array_values($okUrls));
    }

    public function testCustomRedirectView(): void
    {
        $this->app['view']->addNamespace('test', __DIR__ . '/views');
        config(['cmi.redirect_view' => 'test::redirect']);

        $html = (string) CMI::redirect(['oid' => 'ORDER-42', 'amount' => '10', 'email' => 'customer@example.com', 'BillToName' => 'Ishak'], 'n0nce')->getContent();

        self::assertStringContainsString('<form id="custom" action="https://testpayment.cmi.co.ma/fim/est3Dgate" data-nonce="n0nce">', $html);
        self::assertStringContainsString('<input type="hidden" name="oid" value="ORDER-42">', $html);
    }

    public function testMissingRedirectView(): void
    {
        config(['cmi.redirect_view' => 'checkout.missing']);

        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('"checkout.missing" (cmi.redirect_view) does not exist');
        CMI::redirect(['oid' => 'ORDER-42', 'amount' => '10', 'email' => 'customer@example.com', 'BillToName' => 'Ishak']);
    }

    public function testContainerBindings(): void
    {
        self::assertInstanceOf(CMIPaymentGateway::class, $this->app->make(CMIPaymentGateway::class));
        self::assertInstanceOf(CMIApiClient::class, $this->app->make(CMIApiClient::class));
        self::assertSame($this->app->make(CmiManager::class), $this->app->make('cmi'));
        self::assertTrue(Route::has(['cmi.callback', 'cmi.return.ok', 'cmi.return.fail']));
    }

    public function testProductionUrls(): void
    {
        config(['cmi.environment' => 'production', 'app.url' => 'https://shop.example.ma']);
        CMI::flush();

        self::assertSame('https://payment.cmi.co.ma/fim/est3Dgate', CMI::gateway()->getGatewayUrl());
        self::assertSame('https://payment.cmi.co.ma/fim/api', CMI::api()->getApiUrl());
    }

    public function testUnknownEnvironment(): void
    {
        config(['cmi.environment' => 'staging']);
        CMI::flush();

        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('Unknown CMI environment "staging"');
        CMI::gateway();
    }

    public function testMissingCredentialsGiveAClearError(): void
    {
        config(['cmi.client_id' => null]);
        CMI::flush();

        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('set CMI_CLIENT_ID and CMI_STORE_KEY');
        CMI::paymentParams(['oid' => 'X', 'amount' => '1']);
    }

    public function testApiShortcutsWithTheFake(): void
    {
        $fake = CMI::fakeApi()
            ->push(FakeCmiApi::approved('ORDER-1'))
            ->push(FakeCmiApi::orderStatus('ORDER-1', 'C', 15000))
            ->pushTimeout();

        self::assertTrue(CMI::postAuth('ORDER-1', '150')->approved);
        $status = CMI::orderStatus('ORDER-1');
        self::assertSame(OrderStatus::Captured, $status->transaction?->status);

        try {
            CMI::void('ORDER-1');
            self::fail('Expected a timeout');
        } catch (CMIApiException $error) {
            self::assertSame(CMIApiException::TIMEOUT, $error->errorCode);
        }

        $fake->assertSent(static fn (array $request): bool => ($request['Type'] ?? null) === 'PostAuth' && $request['Total'] === '150.00');
        self::assertCount(3, $fake->sent());
        foreach ($fake->sent() as $request) {
            self::assertArrayNotHasKey('Password', $request);
            self::assertSame('600200127', $request['ClientId']);
        }
    }

    public function testApiNotConfigured(): void
    {
        config(['cmi.api.password' => null]);
        CMI::flush();

        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage('CMI_API_USERNAME and CMI_API_PASSWORD');
        CMI::orderStatus('ORDER-1');
    }

    public function testVerifyAcceptsFieldArrays(): void
    {
        self::assertTrue(CMI::verify(Fixtures::approvedCallback())->verified);
        self::assertFalse(CMI::verify([...Fixtures::approvedCallback(), 'amount' => '1'])->verified);
    }
}
