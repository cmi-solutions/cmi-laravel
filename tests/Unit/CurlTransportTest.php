<?php

declare(strict_types=1);

namespace CMI\Tests\Unit;

use CMI\Api\CMIApiClient;
use CMI\Exceptions\CMIApiException;
use PHPUnit\Framework\TestCase;

/**
 * The default cURL transport against a real local HTTP server (php -S).
 */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        self::$port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../fixtures/fake-cmi-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$server = $process;

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if (@file_get_contents('http://127.0.0.1:' . self::$port . '/ready') === 'ready') {
                return;
            }
            usleep(100000);
        }
        self::fail('The local test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private static function client(string $path, float $timeout = 5): CMIApiClient
    {
        return new CMIApiClient('http://127.0.0.1:' . self::$port . $path, '600000123', 'api_user', 'S3cret-API-Passw0rd!', $timeout);
    }

    public function testPostsTheFormWithTheCredentials(): void
    {
        $result = self::client('/api')->postAuth('ORDER-1');

        self::assertTrue($result->approved);
        self::assertSame('type=PostAuth password=yes method=POST', $result->message);
    }

    public function testDecodesTheDeclaredCharset(): void
    {
        self::assertSame('Décliné', self::client('/latin1')->void('ORDER-1')->message);
    }

    public function testTimeout(): void
    {
        $this->assertApiError(static fn () => self::client('/slow', 0.5)->void('ORDER-1'), CMIApiException::TIMEOUT);
    }

    public function testRefusesRedirects(): void
    {
        $this->assertApiError(static fn () => self::client('/redirect')->void('ORDER-1'), CMIApiException::HTTP_STATUS);
    }

    public function testRefusesOversizedAnswers(): void
    {
        $this->assertApiError(static fn () => self::client('/big')->void('ORDER-1'), CMIApiException::INVALID_RESPONSE);
    }

    public function testHttpErrors(): void
    {
        $this->assertApiError(static fn () => self::client('/missing')->void('ORDER-1'), CMIApiException::HTTP_STATUS);
    }

    public function testNetworkErrors(): void
    {
        $client = new CMIApiClient('https://cmi-test.invalid/api', '600000123', 'api_user', 'S3cret-API-Passw0rd!', 5);

        $this->assertApiError(static fn () => $client->void('ORDER-1'), CMIApiException::NETWORK);
    }

    private function assertApiError(\Closure $call, string $code): void
    {
        try {
            $call();
            self::fail("Expected a {$code} error");
        } catch (CMIApiException $error) {
            self::assertSame($code, $error->errorCode, $error->getMessage());
            self::assertStringNotContainsString('S3cret', $error->getMessage());
        }
    }
}
