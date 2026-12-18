<?php

declare(strict_types=1);

namespace CMI\Tests\Unit;

use CMI\Api\CC5Xml;
use CMI\Api\CC5XmlException;
use CMI\Api\CMIApiClient;
use CMI\Api\Http\HttpResponse;
use CMI\Api\OrderStatus;
use CMI\Api\OrderStatusParser;
use CMI\Exceptions\CMIApiException;
use CMI\Exceptions\CMIValidationException;
use CMI\Testing\FakeCmiApi;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The API kit against a fake CMI. Sample answers are the ones in CMI's
 * "API payment integration" guide V2.0.
 */
final class ApiClientTest extends TestCase
{
    private const PASSWORD = 'S3cret-API-Passw0rd!';

    private const ORDER_STATUS = <<<'XML'
        <CC5Response>
              <ErrMsg>Record(s) found for ORDER-17201OMPE17203</ErrMsg>
              <ProcReturnCode>00</ProcReturnCode>
              <Response>Approved</Response>
              <OrderId>ORDER12345</OrderId>
              <TransId>17201OSAE17750</TransId>
              <Extra>
              <AUTH_CODE>332816</AUTH_CODE>
              <HOST_REF_NUM>720114004948</HOST_REF_NUM>
              <CAVV_3D/>
              <AUTH_DTTM>2017-05-20 14:18:00.427</AUTH_DTTM>
              <MDSTATUS/>
              <ORD_ID>ORDER-17201OMPE17203</ORD_ID>
              <TRANS_ID>17201OSAE17750</TRANS_ID>
              <CHARGE_TYPE_CD>S</CHARGE_TYPE_CD>
              <SETTLEID/>
              <TRANS_STAT>C</TRANS_STAT>
              <CAPTURE_DTTM>2017-05-20 14:18:00.427</CAPTURE_DTTM>
              <ORIG_TRANS_AMT>10000</ORIG_TRANS_AMT>
              <CAPTURE_AMT>10000</CAPTURE_AMT>
              <XID_3D/>
              <HOSTDATE>0520-141800</HOSTDATE>
              <PROC_RET_CD>00</PROC_RET_CD>
              <ECI_3D/>
              <ORDERSTATUS>
             ORD_ID:ORDER-17201OMPE17203 CHARGE_TYPE_CD:S ORIG_TRANS_AMT:10000
             CAPTURE_AMT:10000 TRANS_STAT:C AUTH_DTTM:2017-05-20 14:18:00.427
             CAPTURE_DTTM:2017-05-20 14:18:00.427 AUTH_CODE:332816
             TRANS_ID:17201OSAE17750
             </ORDERSTATUS>
             <PAN>4000 00** **** 0010</PAN>
             <NUMCODE>0</NUMCODE>
             </Extra>
        </CC5Response>
        XML;

    private const ORDER_HISTORY = <<<'XML'
        <CC5Response>
            <ErrMsg/>
            <ProcReturnCode>00</ProcReturnCode>
            <Response>Approved</Response>
            <OrderId>ORDER-17201OMPE17203</OrderId>
            <Extra>
            <TRX1>
             C V 10000 10000 2017-05-20 14:20:15.118 2017-05-20 14:20:15.118 2017-05-20
             14:22:21.238 720114004948 217255 00 17201OUPB17934
            </TRX1>
            <TRXCOUNT>2</TRXCOUNT>
            <NUMCODE>0</NUMCODE>
            <TRX2>
             S C 10000 10000 2017-05-20 14:18:00.427 2017-05-20 14:18:00.427
             720114004948 332816 00 17201OSAE17750
             </TRX2>
             </Extra>
        </CC5Response>
        XML;

    private static function client(FakeCmiApi $fake, float $timeout = 30): CMIApiClient
    {
        return new CMIApiClient('https://testpayment.cmi.co.ma/fim/api', '600000123', 'api_user', self::PASSWORD, $timeout, $fake);
    }

    // ------------------------------------------------------------------ statuses

    /** @return iterable<array{string, string, OrderStatus, bool, bool}> */
    public static function statuses(): iterable
    {
        yield ['D', 'S', OrderStatus::Declined, false, false];
        yield ['A', 'S', OrderStatus::Preauthorized, false, false];
        yield ['C', 'S', OrderStatus::Captured, true, false];
        yield ['S', 'S', OrderStatus::Settled, true, false];
        yield ['C', 'C', OrderStatus::Refunded, false, false];
        yield ['S', 'C', OrderStatus::Refunded, false, false];
        yield ['V', 'S', OrderStatus::Voided, false, false];
        yield ['PN', 'S', OrderStatus::Pending, false, true];
        yield ['R', 'S', OrderStatus::ReversalRequired, false, true];
        yield ['NW', 'C', OrderStatus::Processing, false, true];
        yield ['ERR', 'S', OrderStatus::Error, false, false];
        yield ['CNCL', 'S', OrderStatus::Cancelled, false, false];
        yield ['ZZ', 'S', OrderStatus::Unknown, false, false];
        yield [' c ', 's', OrderStatus::Captured, true, false];
    }

    #[DataProvider('statuses')]
    public function testStatusTable(string $code, string $charge, OrderStatus $status, bool $ship, bool $transient): void
    {
        $result = OrderStatus::fromCodes($code, $charge);

        self::assertSame($status, $result);
        self::assertSame($ship, $result->shipmentPossible());
        self::assertSame($transient, $result->transient());
    }

    public function testOrderStatusText(): void
    {
        self::assertSame([
            'ORD_ID' => 'ORDER-1',
            'CHARGE_TYPE_CD' => 'S',
            'AUTH_DTTM' => '2017-05-20 14:18:00.427',
            'AUTH_CODE' => '332816',
            'SETTLEID' => '',
        ], OrderStatusParser::parseOrderStatusText("ORD_ID:ORDER-1\tCHARGE_TYPE_CD:S AUTH_DTTM:2017-05-20 14:18:00.427 AUTH_CODE:332816 SETTLEID:"));
    }

    public function testTabSeparatedHistoryLine(): void
    {
        $entry = OrderStatusParser::parseHistoryLine(implode("\t", [
            'S', 'A', '15000', '', '2024-01-02 10:00:00.1', '', '', 'REF', 'AUTH', '00', 'TID', '', '', '', '05', '2',
        ]));

        self::assertSame(OrderStatus::Preauthorized, $entry->status);
        self::assertSame('150.00', $entry->originalAmount);
        self::assertNull($entry->capturedAmount);
        self::assertSame('2024-01-02 10:00:00.1', $entry->authorizedAt);
        self::assertNull($entry->capturedAt);
        self::assertSame('TID', $entry->transId);
        self::assertSame('05', $entry->eci);
    }

    // ------------------------------------------------------------------ operations

    public function testPostAuthSendsTheDocumentedRequest(): void
    {
        $fake = (new FakeCmiApi())->push(FakeCmiApi::approved('ORDER12345'));
        $result = self::client($fake)->postAuth('ORDER12345', '99.999');

        self::assertTrue($result->approved);
        self::assertSame('17201OSAE17750', $result->transId);
        self::assertSame('VISA', $result->cardBrand);
        self::assertSame('20170520 14:18:00', $result->transactionDate);
        self::assertNull($result->message);
        self::assertSame([
            'Name' => 'api_user',
            'ClientId' => '600000123',
            'Type' => 'PostAuth',
            'OrderId' => 'ORDER12345',
            'Total' => '100.00',
        ], $fake->sent()[0]);
    }

    public function testRequestsCarryThePasswordAndEscapeValues(): void
    {
        $sent = [];
        $client = new CMIApiClient(
            'https://testpayment.cmi.co.ma/fim/api',
            '600000123',
            'api&user',
            ' p<a>ss ',
            30,
            static function (string $url, string $body, array $headers, float $timeout) use (&$sent): HttpResponse {
                parse_str($body, $form);
                $sent = ['url' => $url, 'xml' => $form['DATA'], 'headers' => $headers, 'timeout' => $timeout];

                return new HttpResponse(200, [], FakeCmiApi::approved('A'));
            },
        );
        $client->void('A&B');

        self::assertSame(
            '<?xml version="1.0" encoding="UTF-8"?><CC5Request><Name>api&amp;user</Name><Password> p&lt;a&gt;ss </Password>'
            . '<ClientId>600000123</ClientId><Type>Void</Type><OrderId>A&amp;B</OrderId></CC5Request>',
            $sent['xml'],
        );
        self::assertSame('application/x-www-form-urlencoded; charset=UTF-8', $sent['headers']['Content-Type']);
        self::assertSame(30.0, $sent['timeout']);
    }

    public function testRefunds(): void
    {
        $fake = (new FakeCmiApi())->push(FakeCmiApi::approved('O1'))->push(FakeCmiApi::approved('O1'));
        self::client($fake)->refund('O1', 50);
        self::client($fake)->refund('O1');

        self::assertSame(['Type' => 'Credit', 'OrderId' => 'O1', 'Total' => '50.00', 'Currency' => '504'], array_slice($fake->sent()[0], 2));
        self::assertSame(['Type' => 'Credit', 'OrderId' => 'O1'], array_slice($fake->sent()[1], 2));
    }

    public function testDeclinedIsAResultNotAnException(): void
    {
        $fake = (new FakeCmiApi())->push(FakeCmiApi::declined('O1', 'Montant du remboursement depasse le montant capture'));
        $result = self::client($fake)->refund('O1', '500');

        self::assertFalse($result->approved);
        self::assertSame('Error', $result->response);
        self::assertSame('99', $result->procReturnCode);
        self::assertSame('CORE-2509', $result->errorCode);
        self::assertSame('Montant du remboursement depasse le montant capture', $result->message);
    }

    public function testOrderStatus(): void
    {
        $fake = (new FakeCmiApi())->push(self::ORDER_STATUS);
        $result = self::client($fake)->orderStatus('ORDER12345');

        self::assertTrue($result->found);
        self::assertSame('4000 00** **** 0010', $result->maskedPan);
        $t = $result->transaction;
        self::assertNotNull($t);
        self::assertSame(OrderStatus::Captured, $t->status);
        self::assertTrue($t->shipmentPossible);
        self::assertSame('100.00', $t->originalAmount);
        self::assertSame('100.00', $t->capturedAmount);
        self::assertSame('2017-05-20 14:18:00.427', $t->authorizedAt);
        self::assertSame('332816', $t->authCode);
        self::assertNull($t->settleId);
        self::assertSame(['OrderId' => 'ORDER12345', 'Extra.ORDERSTATUS' => 'QUERY'], array_slice($fake->sent()[0], 2));
    }

    public function testOrderStatusFromTheTextOnly(): void
    {
        $fake = (new FakeCmiApi())->push('<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode>'
            . "<Extra><ORDERSTATUS>TRANS_STAT:A\tCHARGE_TYPE_CD:S\tORIG_TRANS_AMT:9196</ORDERSTATUS></Extra></CC5Response>");
        $t = self::client($fake)->orderStatus('O1')->transaction;

        self::assertSame(OrderStatus::Preauthorized, $t?->status);
        self::assertSame('91.96', $t?->originalAmount);
    }

    public function testOrderNotFound(): void
    {
        $result = self::client((new FakeCmiApi())->push(FakeCmiApi::notFound('X')))->orderStatus('X');

        self::assertFalse($result->found);
        self::assertNull($result->transaction);
        self::assertSame('No record found for X', $result->message);
    }

    public function testOrderHistory(): void
    {
        $result = self::client((new FakeCmiApi())->push(self::ORDER_HISTORY))->orderHistory('ORDER-17201OMPE17203');

        self::assertTrue($result->found);
        self::assertCount(2, $result->transactions);
        [$refund, $sale] = $result->transactions;
        self::assertSame(OrderStatus::Voided, $refund->status);
        self::assertSame('C', $refund->chargeType);
        self::assertSame('2017-05-20 14:20:15.118', $refund->authorizedAt);
        self::assertSame('2017-05-20 14:22:21.238', $refund->voidedAt);
        self::assertSame('17201OUPB17934', $refund->transId);
        self::assertSame(OrderStatus::Captured, $sale->status);
        self::assertSame('332816', $sale->authCode);
        self::assertSame('100.00', $sale->capturedAmount);
    }

    // ------------------------------------------------------------------ errors

    public function testErrors(): void
    {
        $cases = [
            [(new FakeCmiApi())->pushTimeout(), CMIApiException::TIMEOUT],
            [(new FakeCmiApi())->push(new RuntimeException('Connection refused')), CMIApiException::NETWORK],
            [(new FakeCmiApi())->push(new HttpResponse(503)), CMIApiException::HTTP_STATUS],
            [(new FakeCmiApi())->push('<html>Maintenance</html>'), CMIApiException::INVALID_RESPONSE],
            [(new FakeCmiApi())->push(new HttpResponse(200, [], str_repeat('x', 1048577))), CMIApiException::INVALID_RESPONSE],
        ];
        foreach ($cases as [$fake, $code]) {
            try {
                self::client($fake)->void('O1');
                self::fail("Expected {$code}");
            } catch (CMIApiException $error) {
                self::assertSame($code, $error->errorCode);
                self::assertSame('void', $error->operation);
                self::assertNull($error->getPrevious());
                self::assertStringNotContainsString(self::PASSWORD, $error->getMessage());
                self::assertStringNotContainsString(self::PASSWORD, $error->getTraceAsString());
            }
        }
    }

    public function testClosureTransportThatReturnsNoResponse(): void
    {
        $client = new CMIApiClient('https://testpayment.cmi.co.ma/fim/api', '600000123', 'api_user', self::PASSWORD, 30, static fn (): string => 'oops');

        try {
            $client->void('O1');
            self::fail('Expected a NETWORK error');
        } catch (CMIApiException $error) {
            self::assertSame(CMIApiException::NETWORK, $error->errorCode);
            self::assertStringContainsString('returned no response', $error->getMessage());
        }
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function invalidCalls(): iterable
    {
        $client = static fn (): CMIApiClient => self::client(new FakeCmiApi());
        yield 'http url' => [static fn () => new CMIApiClient('http://cmi.example.ma/api', '1', 'u', 'p'), 'apiUrl must be an https:// URL'];
        yield 'empty password' => [static fn () => new CMIApiClient('https://cmi.example.ma/api', '1', 'u', ''), 'password is required'];
        yield 'long client id' => [static fn () => new CMIApiClient('https://cmi.example.ma/api', str_repeat('1', 16), 'u', 'p'), 'at most 15'];
        yield 'control character' => [static fn () => new CMIApiClient('https://cmi.example.ma/api', '1', "u\nx", 'p'), 'control characters'];
        yield 'timeout' => [static fn () => new CMIApiClient('https://cmi.example.ma/api', '1', 'u', 'p', 301), 'timeout must be'];
        yield 'order id' => [static fn () => $client()->void(' '), 'orderId is required'];
        yield 'zero amount' => [static fn () => $client()->postAuth('O1', '0.001'), 'greater than 0'];
        yield 'negative refund' => [static fn () => $client()->refund('O1', -5), 'greater than 0'];
        yield 'currency alone' => [static fn () => $client()->refund('O1', null, 'MAD'), 'currency is only used with amount'];
        yield 'bad currency' => [static fn () => $client()->refund('O1', 5, 'XYZ'), 'Unsupported currency'];
    }

    /** @param \Closure(): mixed $call */
    #[DataProvider('invalidCalls')]
    public function testInvalidCalls(\Closure $call, string $message): void
    {
        $this->expectException(CMIValidationException::class);
        $this->expectExceptionMessage($message);
        $call();
    }

    public function testPasswordNeverShows(): void
    {
        $client = self::client(new FakeCmiApi());

        self::assertStringNotContainsString(self::PASSWORD, print_r($client, true));
        self::assertStringNotContainsString(self::PASSWORD, var_export($client, true));

        $this->expectException(LogicException::class);
        serialize($client);
    }

    // ------------------------------------------------------------------ XML

    public function testXmlReaderRefusesDangerousOrMalformedAnswers(): void
    {
        foreach ([
            '<!DOCTYPE x [<!ENTITY a "b">]><CC5Response/>',
            '<CC5Response><Response>Approved</CC5Response>',
            '<CC5Response></CC5Response><CC5Response></CC5Response>',
            '<Other/>',
            '<CC5Response><a <b>x</b></a></CC5Response>',
            'text<CC5Response/>',
            '<CC5Response>&#xFFFFFFF;</CC5Response>',
        ] as $xml) {
            try {
                CC5Xml::parseResponse($xml);
                self::fail("Accepted: {$xml}");
            } catch (CC5XmlException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testXmlReaderReadsFieldsAndExtra(): void
    {
        $answer = CC5Xml::parseResponse("\u{FEFF}<?xml version=\"1.0\"?><!-- c --><CC5Response><ErrMsg>A &amp; B &#233; &unknown;</ErrMsg>"
            . "<X attr=\"1\"><![CDATA[<raw>]]></X><Extra><TRX1>\n\tS\tA\t \n</TRX1><E/></Extra></CC5Response>");

        self::assertSame(['ErrMsg' => 'A & B é &unknown;', 'X' => '<raw>'], $answer['fields']);
        self::assertSame(['TRX1' => "\tS\tA\t", 'E' => ''], $answer['extra']);
    }

    public function testXmlWriterRefusesWhatXmlCannotCarry(): void
    {
        $this->expectException(CC5XmlException::class);
        CC5Xml::buildRequest([['OrderId', "A\x01B"]]);
    }

    public function testXmlReaderIsLinearOnHostileInput(): void
    {
        $started = microtime(true);
        foreach ([str_repeat('<a>', 300000), '<CC5Response>' . str_repeat('<a/>', 300000) . '</CC5Response>'] as $hostile) {
            try {
                CC5Xml::parseResponse($hostile);
                self::fail('Accepted a hostile answer');
            } catch (CC5XmlException) {
                self::addToAssertionCount(1);
            }
        }
        CC5Xml::parseResponse('<CC5Response><ErrMsg>' . str_repeat('&amp;', 200000) . '</ErrMsg></CC5Response>');

        self::assertLessThan(5, microtime(true) - $started);
    }
}
