<?php

declare(strict_types=1);

namespace CMI\Tests\Feature;

use CMI\Laravel\Facades\CMI;
use CMI\Testing\FakeCmiApi;

final class CommandsTest extends TestCase
{
    public function testCheck(): void
    {
        $this->artisan('cmi:check')
            ->expectsOutputToContain('600200127')
            ->expectsOutputToContain('No order check')
            ->expectsOutputToContain('API kit: configured')
            ->doesntExpectOutputToContain('TEST1234')
            ->assertSuccessful();
    }

    public function testCheckWithoutCredentials(): void
    {
        config(['cmi.store_key' => '']);

        $this->artisan('cmi:check')->expectsOutputToContain('CMI_STORE_KEY')->assertFailed();
    }

    public function testStatus(): void
    {
        CMI::fakeApi()->push(FakeCmiApi::orderStatus('ORDER-1', 'A', 15000));

        $this->artisan('cmi:status', ['order' => 'ORDER-1'])
            ->expectsOutputToContain('ORDER-1')
            ->expectsOutputToContain('150.00')
            ->assertSuccessful();
    }

    public function testStatusNotFound(): void
    {
        CMI::fakeApi()->push(FakeCmiApi::notFound('ORDER-404'));

        $this->artisan('cmi:status', ['order' => 'ORDER-404'])
            ->expectsOutputToContain('did not find order ORDER-404')
            ->assertFailed();
    }

    public function testStatusOnTimeout(): void
    {
        CMI::fakeApi()->pushTimeout();

        $this->artisan('cmi:status', ['order' => 'ORDER-1'])->expectsOutputToContain('timed out')->assertFailed();
    }

    public function testHistory(): void
    {
        CMI::fakeApi()->push(<<<'XML'
            <CC5Response><ErrMsg/><ProcReturnCode>00</ProcReturnCode><Response>Approved</Response><OrderId>ORDER-1</OrderId>
            <Extra><TRXCOUNT>1</TRXCOUNT>
            <TRX1>S C 10000 10000 2017-05-20 14:18:00.427 2017-05-20 14:18:00.427 720114004948 332816 00 17201OSAE17750</TRX1>
            </Extra></CC5Response>
            XML);

        $this->artisan('cmi:history', ['order' => 'ORDER-1'])
            ->expectsOutputToContain('17201OSAE17750')
            ->assertSuccessful();
    }
}
