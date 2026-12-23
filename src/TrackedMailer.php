<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker;

use Closure;
use Illuminate\Contracts\Mail\Mailable as MailableContract;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use R0bdiabl0\EmailTracker\Contracts\BatchContract;
use R0bdiabl0\EmailTracker\Contracts\SentEmailContract;
use R0bdiabl0\EmailTracker\Contracts\TrackedMailerInterface;
use R0bdiabl0\EmailTracker\Contracts\UnsubscribeUrlGenerator;
use R0bdiabl0\EmailTracker\Exceptions\AddressSuppressedException;
use R0bdiabl0\EmailTracker\Exceptions\DailyQuotaExceededException;
use R0bdiabl0\EmailTracker\Exceptions\InvalidSenderAddressException;
use R0bdiabl0\EmailTracker\Exceptions\MaximumSendingRateExceededException;
use R0bdiabl0\EmailTracker\Exceptions\SendFailedException;
use R0bdiabl0\EmailTracker\Exceptions\TemporaryServiceFailureException;
use R0bdiabl0\EmailTracker\Jobs\SendTrackedMailable;
use R0bdiabl0\EmailTracker\Services\EmailValidator;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Throwable;

class TrackedMailer extends Mailer implements TrackedMailerInterface
{
    use TrackedMailerTrait;
    use TrackingTrait;

    /**
     * The original transport (used when resetting provider).
     */
    protected ?TransportInterface $originalTransport = null;

    /**
     * Start a new send with the configured defaults, independently of this mailer.
     */
    public function fresh(): static
    {
        $mailer = clone $this;
        $mailer->disableAllTracking();
        $mailer->batch = null;
        $mailer->initMessageCallback = null;
        $mailer->lastSentMessage = null;
        $mailer->setProvider(config('email-tracker.default_provider', 'ses'));

        return $mailer;
    }

    public function queue($view, $queue = null)
    {
        if (! $view instanceof MailableContract) {
            throw new \InvalidArgumentException('Only mailables may be queued.');
        }

        return $this->dispatchTrackedMailable($view, $queue, $view->delay ?? null);
    }

    public function later($delay, $view, $queue = null)
    {
        if (! $view instanceof MailableContract) {
            throw new \InvalidArgumentException('Only mailables may be queued.');
        }

        return $this->dispatchTrackedMailable($view, $queue, $delay);
    }

    protected function dispatchTrackedMailable(MailableContract $mailable, $queue, $delay)
    {
        $mailable->mailer($this->name);
        $job = new SendTrackedMailable($mailable, $this->provider, $this->trackingSettings(), $this->getBatchId());
        $job->through(array_merge(
            method_exists($mailable, 'middleware') ? $mailable->middleware() : [],
            $mailable->middleware ?? [],
        ));

        if ($queue !== null) {
            $job->onQueue($queue);
        }

        // Match Mailable::newQueuedJob(). Guards keep older Laravel 12 minors working.
        $messageGroup = (property_exists($mailable, 'messageGroup') ? $mailable->messageGroup : null)
            ?? (method_exists($mailable, 'messageGroup') ? $mailable->messageGroup() : null);
        $deduplicator = property_exists($mailable, 'deduplicator') ? $mailable->deduplicator : null;

        if ($deduplicator === null && method_exists($mailable, 'deduplicationId')) {
            /** @phpstan-ignore callable.nonNativeMethod */
            $deduplicator = $mailable->deduplicationId(...);
        }

        $this->applyLaravelQueueOptions($job, $messageGroup, $deduplicator);

        // Laravel leaves the queue factory unset until setQueue() is called.
        /** @var QueueFactory|null $queueFactory */
        $queueFactory = $this->queue;
        $connection = ($queueFactory ?? app(QueueFactory::class))->connection($job->connection);

        return $delay === null
            ? $connection->pushOn($job->queue, $job)
            : $connection->laterOn($job->queue, $delay, $job->delay($delay));
    }

    /**
     * Apply queue group and deduplication when this Laravel version's job supports them.
     *
     * The job argument is typed as object so the method_exists checks stay valid on
     * Laravel 12 minors that do not have these methods yet.
     */
    private function applyLaravelQueueOptions(object $job, mixed $messageGroup, mixed $deduplicator): void
    {
        if (method_exists($job, 'onGroup')) {
            /** @phpstan-ignore method.notFound */
            $job->onGroup($messageGroup);
        }

        if (method_exists($job, 'withDeduplicator')) {
            /** @phpstan-ignore method.notFound */
            $job->withDeduplicator($deduplicator);
        }
    }

    /** @internal */
    public function sendQueued(MailableContract $mailable, string $provider, array $settings, ?int $batchId): void
    {
        $mailer = $this->fresh();
        $mailer->setProvider($provider);

        foreach (array_keys($mailer->trackingSettings()) as $option) {
            $mailer->{$option} = $settings[$option];
        }

        if ($batchId !== null) {
            $batch = ModelResolver::query('batch')->find($batchId);
            if ($batch instanceof BatchContract) {
                $mailer->batch = $batch;
            }
        }

        $mailer->checkMailableSuppression($mailable);
        $mailable->send($mailer);
    }

    /**
     * Handle send exceptions and throw appropriate typed exceptions.
     *
     * @throws DailyQuotaExceededException
     * @throws InvalidSenderAddressException
     * @throws MaximumSendingRateExceededException
     * @throws SendFailedException
     * @throws TemporaryServiceFailureException
     */
    protected function throwException(Throwable $e, Email $symfonyMessage): void
    {
        $errorMessage = $this->parseErrorFromSymfonyTransportException($e->getMessage());
        $errorCode = $this->parseErrorCode($errorMessage);

        $logPrefix = config('email-tracker.log_prefix', 'EMAIL-TRACKER');
        Log::error("{$logPrefix} Error: {$errorMessage}");

        if (Str::contains($errorMessage, '454 Throttling failure: Maximum sending rate exceeded')) {
            throw new MaximumSendingRateExceededException($errorMessage, $errorCode);
        }

        if (Str::contains($errorMessage, '454 Throttling failure: Daily message quota exceeded')) {
            throw new DailyQuotaExceededException($errorMessage, $errorCode);
        }

        if (Str::contains($errorMessage, '554 Message rejected: Email address is not verified')) {
            throw new InvalidSenderAddressException($errorMessage, $errorCode);
        }

        if (Str::contains($errorMessage, '451 Temporary service failure')) {
            throw new TemporaryServiceFailureException($errorMessage, $errorCode);
        }

        if (config('email-tracker.debug')) {
            Log::error("{$logPrefix} Symfony Message: ".print_r($symfonyMessage->getHeaders()->toArray(), true));
        }

        throw new SendFailedException($errorMessage, $errorCode);
    }

    protected function parseErrorFromSymfonyTransportException(string $message): string
    {
        $message = Str::after($message, ' with message "');

        return Str::beforeLast($message, '"');
    }

    protected function parseErrorCode(string $smtpError): int
    {
        return (int) Str::before($smtpError, ' Message');
    }

    /**
     * The last sent message for return value.
     */
    protected ?SentMessage $lastSentMessage = null;

    /**
     * Send the email with tracking.
     *
     * @param  MailableContract|string|array  $view
     * @param  Closure|string|null  $callback
     *
     * @throws AddressSuppressedException
     * @throws DailyQuotaExceededException
     * @throws InvalidSenderAddressException
     * @throws MaximumSendingRateExceededException
     * @throws SendFailedException
     * @throws TemporaryServiceFailureException
     */
    public function send($view, array $data = [], $callback = null): ?SentMessage
    {
        if ($view instanceof MailableContract) {
            return $this->sendMailable($view);
        }

        [$view, $plain, $raw] = $this->parseView($view);

        $data['message'] = $message = $this->createMessage();

        if (! is_null($callback)) {
            $callback($message);
        }

        $this->addContent($message, $view, $plain, $raw, $data);

        if (isset($this->to['address'])) {
            $this->setGlobalToAndRemoveCcAndBcc($message);
        }

        $symfonyMessage = $message->getSymfonyMessage();

        // Check suppression before sending
        $this->checkSuppression($symfonyMessage);

        if ($this->shouldSendMessage($symfonyMessage, $data)) {
            try {
                return $this->sendSymfonyMessage($symfonyMessage);
            } catch (Throwable $e) {
                $this->throwException($e, $symfonyMessage);
            }
        }

        return null;
    }

    /**
     * Send a mailable with suppression checking.
     *
     *
     * @throws AddressSuppressedException
     */
    protected function sendMailable(MailableContract $mailable): ?SentMessage
    {
        // Check suppression for all recipients before sending
        $this->checkMailableSuppression($mailable);

        if ($mailable instanceof ShouldQueue) {
            $this->queue($mailable);

            return null;
        }

        return parent::sendMailable($mailable);
    }

    /**
     * Check if any recipients on a mailable are suppressed.
     *
     *
     * @throws AddressSuppressedException
     */
    protected function checkMailableSuppression(MailableContract $mailable): void
    {
        if (! EmailValidator::isSuppressionEnabled()) {
            return;
        }

        // Collect all recipients from the mailable
        $recipients = [];

        if (property_exists($mailable, 'to')) {
            $recipients = array_merge($recipients, (array) $mailable->to);
        }
        if (property_exists($mailable, 'cc')) {
            $recipients = array_merge($recipients, (array) $mailable->cc);
        }
        if (property_exists($mailable, 'bcc')) {
            $recipients = array_merge($recipients, (array) $mailable->bcc);
        }

        // Also check the global "to" set on the mailer
        if (isset($this->to['address'])) {
            $recipients[] = ['address' => $this->to['address']];
        }

        foreach ($recipients as $recipient) {
            $email = is_array($recipient) ? ($recipient['address'] ?? null) : $recipient;

            if (! $email) {
                continue;
            }

            $reason = EmailValidator::getBlockReason($email, $this->provider);
            if ($reason !== null) {
                throw new AddressSuppressedException($email, $reason);
            }
        }
    }

    /**
     * Check if any recipients are suppressed and throw exception if so.
     *
     * @param  Email  $message  The Symfony email message
     *
     * @throws AddressSuppressedException
     */
    protected function checkSuppression(Email $message): void
    {
        if (! EmailValidator::isSuppressionEnabled()) {
            return;
        }

        // Check all recipients (to, cc, bcc)
        $recipients = array_merge(
            $message->getTo(),
            $message->getCc(),
            $message->getBcc(),
        );

        foreach ($recipients as $address) {
            $email = $address->getAddress();

            $reason = EmailValidator::getBlockReason($email, $this->provider);
            if ($reason !== null) {
                throw new AddressSuppressedException($email, $reason);
            }
        }
    }

    /**
     * Send a Symfony message with tracking.
     */
    protected function sendSymfonyMessage(Email $message): ?SentMessage
    {
        $sentEmail = $this->initMessage($message);

        $message->setHeaders($this->appendToHeaders($message->getHeaders(), $sentEmail));

        $html = $message->getHtmlBody();
        if ($html !== null) {
            $message->html($this->setupTracking((string) $html, $sentEmail));
        } else {
            $this->batch = null;
        }

        // Parent returns Symfony\Component\Mailer\SentMessage, we need to wrap it
        // in Laravel's Illuminate\Mail\SentMessage for type compatibility
        $symfonySentMessage = parent::sendSymfonyMessage($message);

        if ($symfonySentMessage && $sentEmail instanceof Model) {
            $providerMessageId = $symfonySentMessage->getMessageId();
            $original = $symfonySentMessage->getOriginalMessage();

            if ($this->provider === 'ses' && $original instanceof Message) {
                $providerMessageId = $original->getHeaders()->get('X-SES-Message-ID')?->getBodyAsString()
                    ?: $providerMessageId;
            }

            if ($this->provider === 'mailgun') {
                $providerMessageId = trim($providerMessageId, '<>');
            }

            if ($providerMessageId !== '' && $providerMessageId !== $sentEmail->getMessageId()) {
                try {
                    $query = $sentEmail->newModelQuery()->whereKey($sentEmail->getKey());
                    $query->withSavepointIfNeeded(function () use ($query, $sentEmail, $providerMessageId) {
                        if (ModelResolver::hasProviderMessageId($sentEmail)) {
                            $query->update(['provider_message_id' => $providerMessageId]);
                            $sentEmail->setAttribute('provider_message_id', $providerMessageId)
                                ->syncOriginalAttribute('provider_message_id');
                        }
                    });
                } catch (PDOException $e) {
                    $logPrefix = config('email-tracker.log_prefix', 'EMAIL-TRACKER');
                    Log::warning("{$logPrefix} Email was accepted, but its provider message ID could not be saved.", [
                        'sent_email_id' => $sentEmail->getKey(),
                        'database_error_code' => $e->getCode(),
                    ]);
                }
            }
        }

        $this->sendEvent($sentEmail);

        return $symfonySentMessage ? new SentMessage($symfonySentMessage) : null;
    }

    /**
     * Append tracking headers to the message.
     */
    protected function appendToHeaders(Headers $headers, SentEmailContract $email): Headers
    {
        $headers->addIdHeader('Message-ID', $email->getMessageId());

        // Add SES configuration set header if using SES
        if ($this->provider === 'ses') {
            $configSetName = $this->getConfigurationSetName();
            if ($configSetName !== null && $configSetName !== '') {
                $headers->addTextHeader('X-SES-CONFIGURATION-SET', $configSetName);
            }
        }

        // Add List-Unsubscribe headers (RFC 8058) if enabled
        if (! $headers->has('List-Unsubscribe') && $this->shouldAddUnsubscribeHeaders()) {
            $this->addUnsubscribeHeaders($headers, $email);
        }

        return $headers;
    }

    /**
     * Check if unsubscribe headers should be added.
     */
    protected function shouldAddUnsubscribeHeaders(): bool
    {
        // Per-email flag takes precedence
        if ($this->unsubscribeHeaders) {
            return true;
        }

        // Fall back to global config
        return (bool) config('email-tracker.unsubscribe.enabled', false);
    }

    /**
     * Add RFC 8058 List-Unsubscribe headers.
     */
    protected function addUnsubscribeHeaders(Headers $headers, SentEmailContract $email): void
    {
        // Resolve the URL strategy from the container. The default binding lives in
        // EmailTrackerServiceProvider; apps may bind their own UnsubscribeUrlGenerator.
        $unsubscribeUrl = app(UnsubscribeUrlGenerator::class)->generate($email);

        // Build List-Unsubscribe header value
        $listUnsubscribe = "<{$unsubscribeUrl}>";

        // Optionally add mailto: fallback
        $mailto = config('email-tracker.unsubscribe.mailto');
        if ($mailto) {
            $listUnsubscribe = "<mailto:{$mailto}>, {$listUnsubscribe}";
        }

        $headers->addTextHeader('List-Unsubscribe', $listUnsubscribe);

        // RFC 8058 requires this header for one-click unsubscribe
        $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
    }

    /**
     * Get the AWS SES configuration set name.
     */
    protected function getConfigurationSetName(): ?string
    {
        $configurationSet = config('email-tracker.providers.ses.configuration_set', 'legacy');
        if ($configurationSet !== 'legacy') {
            return is_string($configurationSet) && $configurationSet !== '' && $configurationSet !== 'none'
                ? $configurationSet
                : null;
        }

        $region = config('services.ses.region');

        if (! $region) {
            return null;
        }

        return App::environment().'-ses-'.$region;
    }
}
