<?php

declare(strict_types=1);

namespace CMI\Testing;

use Closure;
use CMI\Api\Http\HttpPost;
use CMI\Api\Http\HttpResponse;
use CMI\Api\Http\HttpTimeoutException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * A fake CMI XML API for your tests: queue the answers, then inspect what was sent.
 *
 *     $fake = CMI::fakeApi()->push(FakeCmiApi::approved('ORDER-1'));
 *     CMI::postAuth('ORDER-1');
 *     $fake->assertSent(fn (array $request) => $request['Type'] === 'PostAuth');
 *
 * Recorded requests never contain the API password.
 */
final class FakeCmiApi implements HttpPost
{
    /** @var list<HttpResponse|Throwable|Closure(array<string, mixed>): (HttpResponse|string)|string> */
    private array $queue = [];

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /**
     * Queue one answer: a CC5Response XML string, an HttpResponse, an exception to throw, or a
     * closure that receives the request and returns either.
     *
     * @param HttpResponse|Throwable|Closure(array<string, mixed>): (HttpResponse|string)|string $answer
     */
    public function push(HttpResponse|Throwable|Closure|string $answer): self
    {
        $this->queue[] = $answer;

        return $this;
    }

    /** Make the next call time out. */
    public function pushTimeout(): self
    {
        return $this->push(new HttpTimeoutException('Timed out'));
    }

    public function post(string $url, #[SensitiveParameter] string $body, array $headers, float $timeout): HttpResponse
    {
        parse_str($body, $form);
        $request = self::readRequest(is_string($form['DATA'] ?? null) ? $form['DATA'] : '');
        $this->sent[] = $request;

        $answer = array_shift($this->queue);
        if ($answer === null) {
            throw new RuntimeException('FakeCmiApi: no answer queued for this CMI API call.');
        }
        if ($answer instanceof Closure) {
            $answer = $answer($request);
        }
        if ($answer instanceof Throwable) {
            throw $answer;
        }
        if (is_string($answer)) {
            return new HttpResponse(200, ['content-type' => 'text/xml; charset=UTF-8'], $answer);
        }

        return $answer;
    }

    /**
     * Every request sent, as name => value (Extra children as "Extra.NAME"), without the password.
     *
     * @return list<array<string, mixed>>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /** @param (Closure(array<string, mixed>): bool)|null $callback */
    public function assertSent(?Closure $callback = null): void
    {
        $matching = $callback === null ? $this->sent : array_filter($this->sent, $callback);
        if ($matching === []) {
            throw new RuntimeException('FakeCmiApi: no matching CMI API request was sent.');
        }
    }

    public function assertNothingSent(): void
    {
        if ($this->sent !== []) {
            throw new RuntimeException(sprintf('FakeCmiApi: %d CMI API request(s) were sent.', count($this->sent)));
        }
    }

    // ------------------------------------------------------------------ sample answers

    /** An approved PostAuth / Credit / Void answer. */
    public static function approved(string $orderId, string $transId = '17201OSAE17750'): string
    {
        $oid = htmlspecialchars($orderId, ENT_XML1);

        return "<CC5Response><OrderId>{$oid}</OrderId><GroupId>{$oid}</GroupId><Response>Approved</Response>"
            . "<AuthCode>332816</AuthCode><HostRefNum>720114004948</HostRefNum><ProcReturnCode>00</ProcReturnCode>"
            . "<TransId>{$transId}</TransId><ErrMsg/><Extra><SETTLEID>1</SETTLEID><TRXDATE>20170520 14:18:00</TRXDATE>"
            . '<ERRORCODE/><CARDBRAND>VISA</CARDBRAND><CARDISSUER>CDM</CARDISSUER><NUMCODE>00</NUMCODE></Extra></CC5Response>';
    }

    /** A refused operation (Response=Error, ProcReturnCode 99). */
    public static function declined(string $orderId, string $message = 'Declined', string $errorCode = 'CORE-2509'): string
    {
        $oid = htmlspecialchars($orderId, ENT_XML1);
        $msg = htmlspecialchars($message, ENT_XML1);

        return "<CC5Response><OrderId>{$oid}</OrderId><Response>Error</Response><ProcReturnCode>99</ProcReturnCode>"
            . "<ErrMsg>{$msg}</ErrMsg><Extra><ERRORCODE>{$errorCode}</ERRORCODE><NUMCODE>992509</NUMCODE></Extra></CC5Response>";
    }

    /**
     * An order status answer.
     *
     * @param string $transStat   CMI's TRANS_STAT: A (pre-authorized), C (captured), S, V, D, PN...
     * @param int    $amountCents ORIG_TRANS_AMT and CAPTURE_AMT, in cents
     */
    public static function orderStatus(string $orderId, string $transStat = 'C', int $amountCents = 10000, string $chargeType = 'S'): string
    {
        $oid = htmlspecialchars($orderId, ENT_XML1);
        $captured = in_array($transStat, ['C', 'S'], true) ? $amountCents : 0;

        return "<CC5Response><ErrMsg>Record(s) found for {$oid}</ErrMsg><ProcReturnCode>00</ProcReturnCode>"
            . "<Response>Approved</Response><OrderId>{$oid}</OrderId><TransId>17201OSAE17750</TransId><Extra>"
            . "<AUTH_CODE>332816</AUTH_CODE><HOST_REF_NUM>720114004948</HOST_REF_NUM><AUTH_DTTM>2017-05-20 14:18:00.427</AUTH_DTTM>"
            . "<ORD_ID>{$oid}</ORD_ID><TRANS_ID>17201OSAE17750</TRANS_ID><CHARGE_TYPE_CD>{$chargeType}</CHARGE_TYPE_CD>"
            . "<TRANS_STAT>{$transStat}</TRANS_STAT><ORIG_TRANS_AMT>{$amountCents}</ORIG_TRANS_AMT><CAPTURE_AMT>{$captured}</CAPTURE_AMT>"
            . '<PROC_RET_CD>00</PROC_RET_CD><PAN>4000 00** **** 0010</PAN><NUMCODE>0</NUMCODE></Extra></CC5Response>';
    }

    /** CMI does not know the order. */
    public static function notFound(string $orderId): string
    {
        $oid = htmlspecialchars($orderId, ENT_XML1);

        return "<CC5Response><ErrMsg>No record found for {$oid}</ErrMsg><ProcReturnCode>99</ProcReturnCode>"
            . '<Response>Error</Response><Extra><NUMCODE>99</NUMCODE></Extra></CC5Response>';
    }

    /** @return array<string, mixed> */
    private static function readRequest(string $xml): array
    {
        $request = [];
        if (preg_match('#<CC5Request>(.*)</CC5Request>#s', $xml, $root) !== 1) {
            return $request;
        }
        $extra = [];
        if (preg_match('#<Extra>(.*)</Extra>#s', $root[1], $extraMatch) === 1) {
            preg_match_all('#<([A-Za-z_][\w.\-]*)>([^<]*)</\1>#', $extraMatch[1], $items, PREG_SET_ORDER);
            foreach ($items as $item) {
                $extra['Extra.' . $item[1]] = html_entity_decode($item[2], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            }
            $root[1] = str_replace($extraMatch[0], '', $root[1]);
        }
        preg_match_all('#<([A-Za-z_][\w.\-]*)>([^<]*)</\1>#', $root[1], $elements, PREG_SET_ORDER);
        foreach ($elements as $element) {
            if ($element[1] !== 'Password') {
                $request[$element[1]] = html_entity_decode($element[2], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            }
        }

        return [...$request, ...$extra];
    }
}
