<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Mail;
use R0bdiabl0\EmailTracker\Tests\TestCase;
use ReflectionProperty;

class PostalMailerConfigTest extends TestCase
{
    public function test_postal_mailer_applies_the_configured_connect_timeout_and_retry_limit(): void
    {
        config()->set('mail.mailers.postal', [
            'transport' => 'postal',
            'server_url' => 'https://postal.example.test',
            'key' => 'example',
            'connect_timeout' => 1.5,
            'retries' => 1,
        ]);

        $transport = Mail::mailer('postal')->getSymfonyTransport();
        $client = (new ReflectionProperty($transport, 'client'))->getValue($transport)->getHttpClient();
        $request = new Request('POST', 'send/message');
        $failure = new ConnectException('Connection refused', $request, null, ['errno' => 7]);
        $handler = new MockHandler([$failure, $failure, new Response]);
        $client->getConfig('handler')->setHandler($handler);

        $result = $client->sendAsync($request)->otherwise(fn (ConnectException $exception) => $exception)->wait();

        $this->assertSame(1.5, $client->getConfig('connect_timeout'));
        $this->assertSame($failure, $result);
        $this->assertCount(1, $handler);
        $this->assertSame(200, $handler->getLastOptions()['delay']);
    }
}
