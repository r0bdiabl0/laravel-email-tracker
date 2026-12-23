<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Notifications;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable as LaravelMailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use R0bdiabl0\EmailTracker\Facades\EmailTracker;
use R0bdiabl0\EmailTracker\Services\EmailValidator;
use Symfony\Component\Mime\Email;

/**
 * Optional notification channel for tracked email sending.
 *
 * Usage:
 *   class WelcomeNotification extends Notification
 *   {
 *       public function via($notifiable): array
 *       {
 *           return [EmailTrackerChannel::class];
 *       }
 *
 *       public function toEmailTracker($notifiable): Mailable
 *       {
 *           return new WelcomeMail($notifiable);
 *       }
 *   }
 *
 * Or extend for custom behavior:
 *   class CustomEmailTrackerChannel extends EmailTrackerChannel
 *   {
 *       protected function shouldSend($notifiable, $notification): bool
 *       {
 *           // Add custom logic
 *           return parent::shouldSend($notifiable, $notification);
 *       }
 *   }
 */
class EmailTrackerChannel
{
    /**
     * Send the given notification.
     *
     * @param  mixed  $notifiable
     */
    public function send($notifiable, Notification $notification): void
    {
        $recipient = $this->getRecipient($notifiable);

        if (! $recipient) {
            return;
        }

        if (! $this->shouldSend($notifiable, $notification)) {
            return;
        }

        $this->beforeSend($notifiable, $notification);

        $mailable = $this->buildMessage($notifiable, $notification);

        if (! $mailable) {
            return;
        }

        try {
            $route = $this->getMailRoute($notifiable);
            $name = is_array($route) ? ($route[$recipient] ?? null) : null;
            $result = EmailTracker::enableAllTracking()
                ->to($recipient, $name)
                ->send($mailable);

            $this->afterSend($notifiable, $notification, $result);
        } catch (\Exception $e) {
            $this->onSendFailure($notifiable, $notification, $e);

            throw $e;
        }
    }

    /**
     * Build the mail message from the notification.
     *
     * @param  mixed  $notifiable
     */
    protected function buildMessage($notifiable, Notification $notification): ?Mailable
    {
        // Check for toEmailTracker method first
        if (method_exists($notification, 'toEmailTracker')) {
            return $notification->toEmailTracker($notifiable);
        }

        // Fall back to toMail
        if (method_exists($notification, 'toMail')) {
            $mailMessage = $notification->toMail($notifiable);

            // If it's already a Mailable, return it
            if ($mailMessage instanceof Mailable) {
                return $mailMessage;
            }

            if ($mailMessage instanceof MailMessage) {
                return $this->toMailable($mailMessage, $notification);
            }
        }

        return null;
    }

    private function toMailable(MailMessage $message, Notification $notification): LaravelMailable
    {
        $mailable = new LaravelMailable;
        $data = array_merge($message->data(), [
            '__laravel_notification_id' => $notification->id,
            '__laravel_notification' => $notification::class,
            '__laravel_notification_queued' => $notification instanceof ShouldQueue,
        ]);

        if ($message->view) {
            $mailable->view($message->view, $data);
        } else {
            $mailable->markdown($message->markdown, $data);
            $mailable->theme = $message->theme;
        }

        $mailable->subject($message->subject ?: Str::title(Str::snake(class_basename($notification), ' ')));

        if ($message->from) {
            $mailable->from($message->from[0], $message->from[1] ?? null);
        }

        foreach (['cc', 'bcc', 'replyTo'] as $type) {
            foreach ($message->{$type} as $address) {
                $mailable->{$type}($address[0], $address[1] ?? null);
            }
        }

        foreach ($message->attachments as $attachment) {
            $mailable->attach($attachment['file'], $attachment['options']);
        }

        foreach ($message->rawAttachments as $attachment) {
            $mailable->attachData($attachment['data'], $attachment['name'], $attachment['options']);
        }

        foreach ($message->tags as $tag) {
            $mailable->tag($tag);
        }

        $mailable->metadata($message->metadata);

        if ($message->priority !== null) {
            $mailable->withSymfonyMessage(fn (Email $email) => $email->priority($message->priority));
        }

        foreach ($message->callbacks as $callback) {
            $mailable->withSymfonyMessage($callback);
        }

        return $mailable;
    }

    /**
     * Get the recipient email address from the notifiable.
     *
     * @param  mixed  $notifiable
     */
    protected function getRecipient($notifiable): ?string
    {
        $route = $this->getMailRoute($notifiable);
        if (is_array($route) && $route !== []) {
            $key = array_key_first($route);

            return is_string($key) ? $key : $route[$key];
        }

        if (is_string($route) && $route !== '') {
            return $route;
        }

        // Fall back to email property
        if (isset($notifiable->email)) {
            return $notifiable->email;
        }

        return null;
    }

    private function getMailRoute($notifiable)
    {
        return method_exists($notifiable, 'routeNotificationFor')
            ? ($notifiable->routeNotificationFor('email-tracker') ?? $notifiable->routeNotificationFor('mail'))
            : null;
    }

    /**
     * Determine if the notification should be sent.
     * Override this method to add custom logic like bounce checking.
     *
     * @param  mixed  $notifiable
     */
    protected function shouldSend($notifiable, Notification $notification): bool
    {
        $recipient = $this->getRecipient($notifiable);

        if (! $recipient) {
            return false;
        }

        // Check for bounce/complaint if suppression is enabled
        // Note: Provider-specific check happens in TrackedMailer when sending
        if (EmailValidator::isSuppressionEnabled() && EmailValidator::shouldBlock($recipient)) {
            return false;
        }

        return true;
    }

    /**
     * Called before sending the notification.
     * Override for pre-send logic like logging or rate limiting.
     *
     * @param  mixed  $notifiable
     */
    protected function beforeSend($notifiable, Notification $notification): void
    {
        // Override in subclass for custom behavior
    }

    /**
     * Called after successfully sending the notification.
     * Override for post-send logic like logging.
     *
     * @param  mixed  $notifiable
     * @param  mixed  $result
     */
    protected function afterSend($notifiable, Notification $notification, $result): void
    {
        // Override in subclass for custom behavior
    }

    /**
     * Called when sending fails.
     * Override for error handling logic.
     *
     * @param  mixed  $notifiable
     */
    protected function onSendFailure($notifiable, Notification $notification, \Exception $e): void
    {
        // Override in subclass for custom error handling
    }
}
