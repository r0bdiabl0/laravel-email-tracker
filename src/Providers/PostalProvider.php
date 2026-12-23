<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Providers;

use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use R0bdiabl0\EmailTracker\DataTransferObjects\EmailEventData;
use R0bdiabl0\EmailTracker\Enums\EmailEventType;
use R0bdiabl0\EmailTracker\Events\EmailBounceEvent;
use R0bdiabl0\EmailTracker\Events\EmailDeliveryEvent;
use R0bdiabl0\EmailTracker\ModelResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * Postal webhook provider.
 *
 * Postal is an open-source mail delivery platform.
 *
 * Note: Postal does not support spam complaint webhooks. If you need complaint
 * tracking, consider using a provider like SES, Postmark, or SendGrid that
 * receives feedback loop reports from ISPs.
 *
 * @see https://docs.postalserver.io/developer/webhooks
 */
class PostalProvider extends AbstractProvider
{
    public function getName(): string
    {
        return 'postal';
    }

    /**
     * Handle incoming webhook from Postal.
     *
     * Postal webhook events:
     * - MessageSent: Message was delivered by Postal
     * - MessageDelivered: Message was delivered to recipient's mail server
     * - MessageDelayed: Message delivery is delayed (temporary failure)
     * - MessageBounced: Message bounced (hard bounce)
     * - MessageHeld: Message was held for review
     * - MessageLinkClicked: Recipient clicked a link
     */
    public function handleWebhook(Request $request, ?string $event = null): Response
    {
        $this->logRawPayload($request);

        if (! $this->validateSignature($request)) {
            return response()->json(['success' => false, 'error' => 'Invalid signature'], 403);
        }

        $payload = $request->all();
        $eventType = $payload['event'] ?? $event ?? 'unknown';

        $this->logDebug("Processing Postal event: {$eventType}");

        return match ($eventType) {
            'MessageBounced', 'MessageDeliveryFailed' => $this->handleBounce($payload),
            'MessageDelivered' => $this->handleDelivery($payload),
            'MessageSent' => isset($payload['payload'])
                ? $this->handleDelivery($payload)
                : $this->handleGenericEvent($payload, $eventType),
            'MessageDelayed', 'MessageHeld', 'MessageLinkClicked' => $this->handleGenericEvent($payload, $eventType),
            default => response()->json(['success' => true, 'message' => 'Event type not tracked']),
        };
    }

    /**
     * Handle bounce event.
     */
    protected function handleBounce(array $payload): JsonResponse
    {
        $message = $this->eventMessage($payload);
        $data = $this->parsePayload($payload);
        $messageId = $data->messageId;

        if (! $messageId) {
            $this->logError('Bounce notification missing message ID');

            return response()->json(['success' => false, 'error' => 'Missing message ID'], 400);
        }

        try {
            $sentEmail = $this->findPostalEmail($messageId, $message);
            if ($sentEmail === null || ! $sentEmail->getAttribute('bounce_tracking')) {
                return $this->untrackedEventResponse($data, $sentEmail === null);
            }

            $email = $data->email;

            $storeMetadata = config('email-tracker.store_metadata', false);

            $bounceData = [
                'provider' => $this->getName(),
                'sent_email_id' => $sentEmail->id,
                'type' => $data->bounceType,
                'email' => $email,
                'bounced_at' => $data->timestamp ?? now(),
            ];

            if ($storeMetadata) {
                $bounceData['metadata'] = $payload;
            }

            $emailBounce = ModelResolver::get('email_bounce')::create($bounceData);

            // Always set metadata on model for event listeners
            $emailBounce->setAttribute('metadata', $payload);

            event(new EmailBounceEvent($emailBounce));

            $this->logDebug("Bounce processed for: {$email}");

            return response()->json(['success' => true, 'message' => 'Bounce processed']);
        } catch (Exception $e) {
            $this->logError("Failed to process bounce: {$e->getMessage()}");

            return response()->json(['success' => false, 'error' => 'Processing failed'], 500);
        }
    }

    /**
     * Handle delivery event.
     */
    protected function handleDelivery(array $payload): JsonResponse
    {
        $message = $this->eventMessage($payload);
        $data = $this->parsePayload($payload);
        $messageId = $data->messageId;

        if (! $messageId) {
            $this->logError('Delivery notification missing message ID');

            return response()->json(['success' => false, 'error' => 'Missing message ID'], 400);
        }

        try {
            $sentEmail = $this->findPostalEmail($messageId, $message);
            if ($sentEmail === null || ! $sentEmail->getAttribute('delivery_tracking')) {
                return $this->untrackedEventResponse($data, $sentEmail === null);
            }

            $sentEmail->setDeliveredAt($data->timestamp ?? now());

            event(new EmailDeliveryEvent($sentEmail));

            $this->logDebug("Delivery processed for message: {$messageId}");

            return response()->json(['success' => true, 'message' => 'Delivery processed']);
        } catch (Exception $e) {
            $this->logError("Failed to process delivery: {$e->getMessage()}");

            return response()->json(['success' => false, 'error' => 'Processing failed'], 500);
        }
    }

    private function findPostalEmail(string $messageId, array $message): ?Model
    {
        $fallbackId = $this->extractMessageId($message);
        $sentEmail = $this->findEmailByMessageId($messageId, fallbackId: $fallbackId);
        $rfcMessageId = trim($message['message_id'] ?? '', '<>');

        return $sentEmail ?? ($rfcMessageId !== '' && $rfcMessageId !== $messageId && $rfcMessageId !== $fallbackId
            ? ModelResolver::query('sent_email')->where('message_id', $rfcMessageId)->first()
            : null);
    }

    private function untrackedEventResponse(EmailEventData $data, bool $messageMissing): JsonResponse
    {
        if ($messageMissing && $data->timestamp?->isAfter(now()->subMinutes(10))) {
            return response()->json(['success' => false, 'error' => 'Postal event did not match a message.'], 409);
        }

        $this->logDebug("Message ID ({$data->messageId}) not found or tracking disabled. Skipping...");

        return response()->json(['success' => true, 'message' => 'Message not tracked']);
    }

    /**
     * Handle generic events - log only for now.
     */
    protected function handleGenericEvent(array $payload, string $eventType): JsonResponse
    {
        $data = $this->parsePayload($payload);
        $messageId = $data->messageId ?: 'unknown';

        $this->logDebug("Received {$eventType} ({$data->eventType->value}) for message: {$messageId}");

        $response = ['success' => true, 'message' => "Event {$eventType} acknowledged"];
        if ($data->eventType === EmailEventType::Rejected) {
            $response['status'] = $data->eventType->value;
        }

        return response()->json($response);
    }

    /**
     * Read the original tracking header when included, or the RFC Message-ID.
     */
    protected function extractMessageId(array $message): ?string
    {
        // Preserve the X-Message-ID fallback for legacy payloads that include headers.
        $headers = $message['headers'] ?? [];
        if (isset($headers['x-message-id'])) {
            // Strip angle brackets if present (e.g., "<uuid@domain>" -> "uuid@domain")
            return trim($headers['x-message-id'], '<>');
        }

        return isset($message['message_id']) ? trim($message['message_id'], '<>') : null;
    }

    /**
     * Determine bounce type from Postal payload.
     */
    protected function determineBounceType(array $payload): string
    {
        $payload = $payload['payload'] ?? $payload;
        $output = strtolower(($payload['details'] ?? '').' '.($payload['output'] ?? ''));

        if (($payload['status'] ?? null) === 'HardFail' || str_contains($output, 'permanent') || str_contains($output, '550')) {
            return 'Permanent';
        }

        if (($payload['status'] ?? null) === 'SoftFail' || str_contains($output, 'temporary') || str_contains($output, '451')) {
            return 'Transient';
        }

        return 'Permanent';
    }

    /**
     * Parse webhook payload into standardized EmailEventData.
     */
    public function parsePayload(array $payload): EmailEventData
    {
        $message = $this->eventMessage($payload);
        $body = $payload['payload'] ?? $payload;
        $timestamp = $body['bounce']['timestamp'] ?? $body['timestamp'] ?? $payload['timestamp'] ?? null;

        return new EmailEventData(
            messageId: (string) ($message['id'] ?? $this->extractMessageId($message) ?? ''),
            email: $message['to'] ?? $message['rcpt_to'] ?? $body['to'] ?? '',
            provider: $this->getName(),
            eventType: $this->mapEventType($payload['event'] ?? 'unknown'),
            timestamp: $timestamp !== null ? Carbon::createFromTimestamp($timestamp) : null,
            bounceType: $this->determineBounceType($payload),
            diagnosticCode: $body['output'] ?? $body['details'] ?? null,
            metadata: $payload,
        );
    }

    private function eventMessage(array $payload): array
    {
        $body = $payload['payload'] ?? $payload;

        return $body['original_message'] ?? $body['message'] ?? [];
    }

    public function validateSignature(Request $request): bool
    {
        $publicKey = trim((string) $this->getConfig('public_key'));
        if ($publicKey === '') {
            if ((string) $this->getConfig('webhook_key') === '') {
                return (bool) config('email-tracker.webhooks.allow_unsigned', true);
            }

            static $loggedMissingPublicKey = false;
            if (! $loggedMissingPublicKey) {
                $this->logError('Set providers.postal.public_key to verify signatures. Postal rejects webhooks with only webhook_key configured.');
                $loggedMissingPublicKey = true;
            }

            return false;
        }

        $signature = base64_decode((string) $request->header('X-Postal-Signature'), true);
        if ($signature === false || $signature === '') {
            $this->logError('Webhook signature validation failed');

            return false;
        }

        if (! str_starts_with($publicKey, '-----BEGIN ')) {
            $base64Key = preg_replace('/\s+/', '', $publicKey) ?? '';
            $publicKey = "-----BEGIN PUBLIC KEY-----\n".chunk_split($base64Key, 64, "\n")."-----END PUBLIC KEY-----\n";
        }

        $key = openssl_pkey_get_public($publicKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        $valid = $details !== false
            && $details['type'] === OPENSSL_KEYTYPE_RSA
            && openssl_verify($request->getContent(), $signature, $key, OPENSSL_ALGO_SHA1) === 1;

        if (! $valid) {
            $this->logError('Webhook signature validation failed');
        }

        return $valid;
    }

    /**
     * Map Postal event type to EmailEventType.
     */
    protected function mapEventType(string $event): EmailEventType
    {
        return match ($event) {
            'MessageSent' => EmailEventType::Sent,
            'MessageDelivered' => EmailEventType::Delivered,
            'MessageBounced', 'MessageDeliveryFailed' => EmailEventType::Bounced,
            'MessageHeld' => EmailEventType::Rejected,
            'MessageLinkClicked' => EmailEventType::Clicked,
            default => EmailEventType::Sent,
        };
    }
}
