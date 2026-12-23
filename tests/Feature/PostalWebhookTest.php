<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use R0bdiabl0\EmailTracker\Enums\EmailEventType;
use R0bdiabl0\EmailTracker\Models\SentEmail;
use R0bdiabl0\EmailTracker\Providers\PostalProvider;
use R0bdiabl0\EmailTracker\Tests\TestCase;

class PostalWebhookTest extends TestCase
{
    public static function events(): array
    {
        return [
            'bounce' => ['MessageBounced', EmailEventType::Bounced, 'Permanent'],
            'failure' => ['MessageDeliveryFailed', EmailEventType::Bounced, 'Permanent'],
            'held' => ['MessageHeld', EmailEventType::Rejected, null],
        ];
    }

    #[DataProvider('events')]
    public function test_signed_postal_events(string $event, EmailEventType $type, ?string $bounceType): void
    {
        $email = SentEmail::create([
            'provider' => 'postal',
            'message_id' => 'tracker@example.com',
            'email' => 'recipient@example.com',
            'bounce_tracking' => true,
        ]);
        $email->forceFill(['provider_message_id' => '12345'])->save();
        $message = ['id' => 12345, 'message_id' => 'postal@example.com', 'to' => $email->email];
        $payload = ['event' => $event, 'payload' => match ($event) {
            'MessageBounced' => [
                'original_message' => $message,
                'bounce' => ['id' => 12347, 'to' => 'return@example.com', 'timestamp' => 1477945179.12994],
            ],
            'MessageDeliveryFailed' => [
                'message' => $message, 'status' => 'HardFail',
                'details' => 'Delivery failed', 'output' => '550 Mailbox unavailable', 'timestamp' => 1477945179.12994,
            ],
            'MessageHeld' => ['message' => $message, 'status' => 'Held', 'details' => 'Held for review'],
        }];

        $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($privateKey);
        $publicKey = openssl_pkey_get_details($privateKey)['key'];
        if ($event === 'MessageHeld') {
            $publicKey = preg_replace('/-----[^-]+-----|\s+/', '', $publicKey);
        }
        config(['email-tracker.providers.postal.public_key' => $publicKey]);

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertTrue(openssl_sign($body, $signature, $privateKey, OPENSSL_ALGO_SHA1));
        $provider = new PostalProvider;
        $this->assertSame(403, $provider->handleWebhook($this->request($body.' ', base64_encode($signature)))->getStatusCode());
        $this->assertDatabaseCount('email_bounces', 0);
        $response = $provider->handleWebhook($this->request($body, base64_encode($signature)));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($type, $provider->parsePayload($payload)->eventType);

        if ($bounceType === null) {
            $this->assertSame('rejected', json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['status']);
            $this->assertDatabaseCount('email_bounces', 0);
        } else {
            $this->assertDatabaseHas('email_bounces', [
                'sent_email_id' => $email->id,
                'email' => $email->email,
                'type' => $bounceType,
            ]);
        }
    }

    public function test_legacy_key_is_ignored_with_one_warning(): void
    {
        config(['email-tracker.providers.postal.webhook_key' => 'legacy-test']);
        Log::shouldReceive('warning')->once()->with(\Mockery::pattern('/webhook_key.*public_key/'));

        $provider = new PostalProvider;
        $this->assertTrue($provider->validateSignature($this->request('{}')));
        $this->assertTrue($provider->validateSignature($this->request('{}')));
    }

    private function request(string $body, string $signature = ''): Request
    {
        return Request::create('/', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_POSTAL_SIGNATURE' => $signature,
        ], content: $body);
    }
}
