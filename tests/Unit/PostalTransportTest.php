<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Postal\Client;
use Postal\Send\Message as SendMessage;
use R0bdiabl0\EmailTracker\Transports\PostalTransport;
use ReflectionProperty;

class PostalTransportTest extends TestCase
{
    public function test_postal_sdk_classes_exist(): void
    {
        $this->assertTrue(class_exists(Client::class), 'Postal\Client class should exist');
        $this->assertTrue(class_exists(SendMessage::class), 'Postal\Send\Message class should exist');
    }

    public function test_transport_can_be_instantiated(): void
    {
        $transport = new PostalTransport('https://postal.example.com', 'test-api-key');

        $this->assertInstanceOf(PostalTransport::class, $transport);
    }

    public function test_transport_string_representation(): void
    {
        $transport = new PostalTransport('https://postal.example.com', 'test-api-key');

        $this->assertSame('postal', (string) $transport);
    }

    public function test_client_uses_the_postal_endpoint_header_and_default_timeouts(): void
    {
        $transport = new PostalTransport('https://postal.example.test', 'test-api-key');
        $client = (new ReflectionProperty($transport, 'client'))->getValue($transport)->getHttpClient();

        $this->assertSame(3.0, $client->getConfig('connect_timeout'));
        $this->assertSame(30.0, $client->getConfig('timeout'));
        $this->assertSame('https://postal.example.test/api/v1/', (string) $client->getConfig('base_uri'));
        $this->assertSame('test-api-key', $client->getConfig('headers')['X-Server-API-Key']);
    }

    public function test_client_does_not_resend_after_an_upload_times_out(): void
    {
        $transport = new PostalTransport('https://postal.example.test', 'test-api-key');
        $client = (new ReflectionProperty($transport, 'client'))->getValue($transport)->getHttpClient();
        $request = new Request('POST', 'send/message');
        $handler = new MockHandler([
            new ConnectException('Read timeout', $request, null, ['errno' => 28, 'size_upload' => 128.0]),
            new Response,
        ]);
        $client->getConfig('handler')->setHandler($handler);

        $this->expectException(ConnectException::class);

        $client->send($request);
    }

    #[DataProvider('connectionFailures')]
    public function test_retry_decider_checks_connection_failure_and_limit(array $context, int $retries, bool $expected): void
    {
        $request = new Request('POST', 'send/message');
        $exception = new ConnectException('Connection failure', $request, null, $context);

        $this->assertSame($expected, PostalTransport::retryDecider(2)($retries, $request, null, $exception));
    }

    public static function connectionFailures(): array
    {
        return [
            'DNS resolution failure' => [['errno' => 6], 0, true],
            'connection failure' => [['errno' => 7], 0, true],
            'TLS handshake failure' => [['errno' => 35], 1, true],
            'timeout before upload' => [['errno' => 28, 'size_upload' => 0], 0, true],
            'timeout with cURL float zero' => [['errno' => 28, 'size_upload' => 0.0], 0, true],
            'timeout after upload' => [['errno' => 28, 'size_upload' => 128.0], 0, false],
            'timeout with unknown upload size' => [['errno' => 28], 0, false],
            'connection closed without a response' => [['errno' => 52], 0, false],
            'retry limit reached' => [['errno' => 7], 2, false],
        ];
    }

    public function test_retry_decider_rejects_a_request_exception_or_response(): void
    {
        $request = new Request('POST', 'send/message');
        $exception = new RequestException('Request failed', $request, null, null, ['errno' => 7]);
        $decider = PostalTransport::retryDecider(2);

        $this->assertFalse($decider(0, $request, null, $exception));
        $this->assertFalse($decider(0, $request, new Response(503)));
    }
}
