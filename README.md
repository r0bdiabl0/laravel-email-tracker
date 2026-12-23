# Laravel Email Tracker

[![Latest Version on Packagist](https://img.shields.io/packagist/v/r0bdiabl0/laravel-email-tracker.svg?style=flat-square)](https://packagist.org/packages/r0bdiabl0/laravel-email-tracker)
[![Total Downloads](https://img.shields.io/packagist/dt/r0bdiabl0/laravel-email-tracker.svg?style=flat-square)](https://packagist.org/packages/r0bdiabl0/laravel-email-tracker)
[![License](https://img.shields.io/packagist/l/r0bdiabl0/laravel-email-tracker.svg?style=flat-square)](https://packagist.org/packages/r0bdiabl0/laravel-email-tracker)

A **multi-provider email tracking and bounce management package** for Laravel that provides unified tracking for opens, clicks, bounces, complaints, and deliveries across **AWS SES, Resend, Postal, Mailgun, SendGrid, and Postmark**. Includes optional suppression to automatically skip sending to problematic addresses.

## Table of Contents

- [What This Package Does](#what-this-package-does)
- [What This Package Does NOT Do](#what-this-package-does-not-do)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Basic Usage](#basic-usage)
- [Webhook Setup](#webhook-setup)
  - [AWS SES Setup](#aws-ses-setup)
  - [Resend Setup](#resend-setup)
  - [Mailgun Setup](#mailgun-setup)
  - [SendGrid Setup](#sendgrid-setup)
  - [Postmark Setup](#postmark-setup)
  - [Postal Setup](#postal-setup)
- [Security Considerations](#security-considerations)
- [One-Click Unsubscribe (RFC 8058)](#one-click-unsubscribe-rfc-8058)
- [Events](#events)
- [Suppression (Bounce Management)](#suppression-bounce-management)
- [Database Schema](#database-schema)
- [Querying Data](#querying-data)
- [Migrating from juhasev/laravel-ses](#migrating-from-juhasevlaravel-ses)
- [Admin Panel Plugins](#admin-panel-plugins)
- [Laravel Boost AI Integration](#laravel-boost-ai-integration)
- [Extending](#extending)
  - [Custom Providers](#custom-providers)
  - [Custom Models](#custom-models)
- [Testing](#testing)
  - [Testing with `EmailTracker::fake()`](#testing-with-emailtrackerfake)
- [Troubleshooting](#troubleshooting)
- [Contributing](#contributing)
- [License](#license)
- [Credits](#credits)

## What This Package Does

- **Tracks Sent Emails** - Stores records of all emails sent through the package with their message IDs
- **Open Tracking** - Injects a 1x1 tracking pixel to detect when recipients open emails
- **Link Click Tracking** - Rewrites links to track when recipients click them, with click counts
- **Bounce Handling** - Receives and processes bounce notifications from email providers via webhooks
- **Complaint Handling** - Tracks spam complaints reported by recipients
- **Delivery Confirmation** - Records successful deliveries reported by email providers
- **Batch Grouping** - Organize emails into named batches for campaigns or bulk sends
- **Multi-Provider Support** - Unified interface across 6 major email providers
- **Suppression** - Optionally skip sending to previously bounced or complained addresses (bounce management)
- **One-Click Unsubscribe** - RFC 8058 compliant List-Unsubscribe headers for improved deliverability
- **Event Dispatching** - Laravel events for all tracking activities for your own listeners

## What This Package Does NOT Do

- **Does NOT send emails** - This package tracks emails sent via Laravel's mail system. You still need to configure Laravel Mail with your provider (SES, Mailgun, etc.)
- **Does NOT provide SMTP services** - You need your own email provider account
- **Does NOT guarantee open tracking accuracy** - Many email clients block tracking pixels. Open tracking should be considered a lower-bound estimate
- **Does NOT track replies** - This package tracks delivery events, not incoming mail
- **Does NOT provide analytics dashboards** - It stores data in your database; you build your own reports or use tools like Filament
- **Does NOT provide a template builder** - You design emails using Laravel's Mailable and Blade views (which are fully supported and tracked)
- **Does NOT replace your email provider's dashboard** - It supplements it with data in your own database

## Requirements

- PHP 8.2+
- Laravel 12 and 13 are tested. Laravel 11 has reached end of life and remains in the 1.x Composer constraints.
- An email provider account (AWS SES, Resend, Postal, Mailgun, SendGrid, or Postmark)

## Installation

```bash
composer require r0bdiabl0/laravel-email-tracker
```

Run the install command:

```bash
php artisan email-tracker:install
```

This will:
1. Publish the configuration file to `config/email-tracker.php`
2. Publish the migrations
3. Optionally run the migrations

## Configuration

### Environment Variables

Add these to your `.env` file:

```env
# =============================================================================
# CORE SETTINGS
# =============================================================================

# Default provider (ses, resend, postal, mailgun, sendgrid, postmark)
EMAIL_TRACKER_DEFAULT_PROVIDER=ses

# Optional table prefix (leave empty for no prefix)
EMAIL_TRACKER_TABLE_PREFIX=

# Enable/disable route registration
EMAIL_TRACKER_ROUTES_ENABLED=true

# Route prefix for all email tracker routes (default: email-tracker)
EMAIL_TRACKER_ROUTE_PREFIX=email-tracker

# Debug logging (disable in production)
EMAIL_TRACKER_DEBUG=false

# Log message prefix
EMAIL_TRACKER_LOG_PREFIX=EMAIL-TRACKER

# =============================================================================
# PROVIDER SETTINGS
# =============================================================================

# Enable/disable providers
EMAIL_TRACKER_SES_ENABLED=true
EMAIL_TRACKER_RESEND_ENABLED=false
EMAIL_TRACKER_POSTAL_ENABLED=false
EMAIL_TRACKER_MAILGUN_ENABLED=false
EMAIL_TRACKER_SENDGRID_ENABLED=false
EMAIL_TRACKER_POSTMARK_ENABLED=false

# AWS SES specific settings
EMAIL_TRACKER_SNS_VALIDATOR=true              # Validate SNS message signatures (recommended)
EMAIL_TRACKER_SES_CONFIGURATION_SET=legacy   # Use none to omit the header

# Webhook verification settings (provider-specific)
RESEND_WEBHOOK_SECRET=whsec_...               # Resend: Svix webhook signature
MAILGUN_WEBHOOK_SIGNING_KEY=key-...           # Mailgun: HMAC-SHA256 signing key
SENDGRID_VERIFICATION_KEY="-----BEGIN..."     # SendGrid: ECDSA public key (PEM format)
POSTAL_WEBHOOK_PUBLIC_KEY=your-public-key     # Postal server public key (PEM or base64)
POSTMARK_WEBHOOK_TOKEN=your-token             # Postmark: X-Postmark-Webhook-Token header

# =============================================================================
# SUPPRESSION / BOUNCE MANAGEMENT (disabled by default)
# =============================================================================

# Automatically skip sending to problematic addresses (recommended for production)
EMAIL_TRACKER_SKIP_BOUNCED=false              # Set true to suppress bounced addresses
EMAIL_TRACKER_SKIP_COMPLAINED=false           # Set true to suppress addresses that complained (spam)

# =============================================================================
# ONE-CLICK UNSUBSCRIBE (RFC 8058)
# =============================================================================

EMAIL_TRACKER_UNSUBSCRIBE_ENABLED=false       # Enable List-Unsubscribe headers
EMAIL_TRACKER_UNSUBSCRIBE_MAILTO=             # Optional mailto: fallback address
EMAIL_TRACKER_UNSUBSCRIBE_EXPIRATION=0        # Signature expiration in hours (0 = never)
EMAIL_TRACKER_UNSUBSCRIBE_REDIRECT=           # Redirect URL after unsubscribe (null = JSON)

# =============================================================================
# METADATA / STORAGE OPTIONS
# =============================================================================

# Store raw webhook payloads in metadata column (default: false)
# When false, metadata is still available in events for real-time processing
EMAIL_TRACKER_STORE_METADATA=false

# =============================================================================
# OTHER OPTIONS
# =============================================================================

# Enable legacy routes for backwards compatibility with juhasev/laravel-ses
EMAIL_TRACKER_LEGACY_ROUTES=false
```

### Table Names

By default, tables are created without a prefix:
- `sent_emails`
- `email_opens`
- `email_bounces`
- `email_complaints`
- `email_links`
- `batches`

With a prefix like `tracker`:
- `tracker_sent_emails`
- `tracker_email_bounces`
- etc.

### Enable Providers

Enable only the providers you use:

```php
// config/email-tracker.php
'providers' => [
    'ses' => [
        'enabled' => env('EMAIL_TRACKER_SES_ENABLED', true),
        'sns_validator' => true, // Validate SNS message signatures
    ],
    'resend' => [
        'enabled' => env('EMAIL_TRACKER_RESEND_ENABLED', false),
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
    ],
    'mailgun' => [
        'enabled' => env('EMAIL_TRACKER_MAILGUN_ENABLED', false),
        'webhook_signing_key' => env('MAILGUN_WEBHOOK_SIGNING_KEY'),
    ],
    // ... etc.
],
```

### Transport Configuration

The package provides custom Symfony transports for providers that need HTTP API access for full tracking support. Configure these in your `config/mail.php`:

```php
// config/mail.php
'mailers' => [
    // Resend API transport (recommended for full tracking)
    'resend' => [
        'transport' => 'resend',
        'key' => env('RESEND_API_KEY'),
        'timeout' => 30, // Optional, in seconds
    ],

    // Postal API transport (recommended for full tracking)
    'postal' => [
        'transport' => 'postal',
        'server_url' => env('POSTAL_URL'),
        'key' => env('POSTAL_API_KEY'),
        'timeout' => 30,
        'connect_timeout' => 3,
        'retries' => 2,
    ],

    // SES, Mailgun, Postmark use Laravel/Symfony built-in transports
    // SendGrid uses SMTP
],
```

**Provider Transport Summary:**

| Provider  | Transport Type | SDK Required |
|-----------|----------------|--------------|
| AWS SES   | Laravel built-in (`ses`) | `aws/aws-sdk-php` (included) |
| Resend    | Package transport (`resend`) | `resend/resend-php` (optional) |
| Postal    | Package transport (`postal`) | `postal/postal` (optional) |
| Mailgun   | Symfony built-in (`mailgun`) | `symfony/mailgun-mailer` |
| Postmark  | Symfony built-in (`postmark`) | `symfony/postmark-mailer` |
| SendGrid  | SMTP | None |

Install optional SDKs as needed:

```bash
# For Resend API transport
composer require resend/resend-php

# For Postal API transport
composer require postal/postal

# For Mailgun transport
composer require symfony/mailgun-mailer

# For Postmark transport
composer require symfony/postmark-mailer
```

### Using Multiple Providers

You can enable multiple providers simultaneously and switch between them per-send:

```env
# Set your default provider
EMAIL_TRACKER_DEFAULT_PROVIDER=ses

# Enable multiple providers
EMAIL_TRACKER_SES_ENABLED=true
EMAIL_TRACKER_RESEND_ENABLED=true
EMAIL_TRACKER_MAILGUN_ENABLED=true
```

```php
use R0bdiabl0\EmailTracker\Facades\EmailTracker;

// Uses the default provider (from EMAIL_TRACKER_DEFAULT_PROVIDER)
EmailTracker::enableAllTracking()
    ->to('user@example.com')
    ->send(new WelcomeMail($user));

// Override to use a specific provider for this send
// Automatically switches to the Resend transport
EmailTracker::provider('resend')
    ->enableAllTracking()
    ->to('user@example.com')
    ->send(new WelcomeMail($user));

// Use Mailgun for transactional emails
EmailTracker::provider('mailgun')
    ->enableAllTracking()
    ->to('user@example.com')
    ->send(new OrderConfirmation($order));
```

Each provider has its own webhook endpoint. When you receive bounce/complaint notifications, they'll be routed to the correct handler based on the URL:
- SES: `POST /email-tracker/webhook/ses`
- Resend: `POST /email-tracker/webhook/resend`
- Mailgun: `POST /email-tracker/webhook/mailgun`
- etc.

The `provider` column in the database tracks which service sent each email, allowing you to query statistics by provider.

## Basic Usage

### Sending Tracked Emails

```php
use R0bdiabl0\EmailTracker\Facades\EmailTracker;

// Enable all tracking (opens, links, bounces, complaints, deliveries)
// Note: This does NOT enable unsubscribe headers - use enableUnsubscribeHeaders() separately
EmailTracker::enableAllTracking()
    ->to('user@example.com')
    ->send(new WelcomeMail($user));

// With unsubscribe headers for bulk/marketing emails
EmailTracker::enableAllTracking()
    ->enableUnsubscribeHeaders()  // Add RFC 8058 List-Unsubscribe headers
    ->to('user@example.com')
    ->send(new MarketingMail($user));

// With batch grouping for campaigns
EmailTracker::enableAllTracking()
    ->setBatch('welcome-campaign-2024')
    ->to('user@example.com')
    ->send(new WelcomeMail($user));

// Enable specific tracking only
EmailTracker::enableOpenTracking()
    ->enableLinkTracking()
    ->to('user@example.com')
    ->send(new WelcomeMail($user));

// Specify provider explicitly
EmailTracker::provider('resend')
    ->enableAllTracking()
    ->to('user@example.com')
    ->send(new WelcomeMail($user));
```

Tracking options are scoped to the current request or queue job. Use `EmailTracker::fresh()` to get an independent mailer with the configured defaults. Calls to `queue()` and `later()` carry the tracking flags, batch, and selected provider into the job. An initialization callback set with `useInitMessageCallback()` applies to synchronous sends.

To leave a link out of click tracking, add `data-email-tracker="off"` to its anchor. URLs with a `signature=` query parameter also keep their original address.

### Using the TracksWithEmail Trait (Optional)

Add the trait to your Mailable for convenience methods:

```php
use Illuminate\Mail\Mailable;
use R0bdiabl0\EmailTracker\Traits\TracksWithEmail;

class WelcomeMail extends Mailable
{
    use TracksWithEmail;

    public function build()
    {
        return $this->view('emails.welcome');
    }
}

// Static methods for quick sending
WelcomeMail::sendTracked('user@example.com', batch: 'welcome');
WelcomeMail::queueTracked(['user@example.com'], batch: 'welcome', queue: 'emails');
```

### Using the Notification Channel (Optional)

Return `EmailTrackerChannel::class` from `via()` to send a tracked email. An existing `toMail()` method can return a Laravel `MailMessage`. To supply a mailable specifically for this channel, return it from `toEmailTracker()`.

```php
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use R0bdiabl0\EmailTracker\Notifications\EmailTrackerChannel;

class WelcomeNotification extends Notification
{
    public function via($notifiable): array
    {
        return [EmailTrackerChannel::class];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Welcome')
            ->line('Thanks for joining.');
    }
}

$user->notify(new WelcomeNotification);
```

## Webhook Setup

Your email provider will send event notifications (bounces, complaints, deliveries) to these webhook URLs. You must configure these URLs in each provider's dashboard.

### Webhook URLs

| Provider  | Webhook URL |
|-----------|-------------|
| AWS SES   | `https://your-app.com/email-tracker/webhook/ses/bounce`<br>`https://your-app.com/email-tracker/webhook/ses/complaint`<br>`https://your-app.com/email-tracker/webhook/ses/delivery` |
| Resend    | `https://your-app.com/email-tracker/webhook/resend` |
| Postal    | `https://your-app.com/email-tracker/webhook/postal` |
| Mailgun   | `https://your-app.com/email-tracker/webhook/mailgun` |
| SendGrid  | `https://your-app.com/email-tracker/webhook/sendgrid` |
| Postmark  | `https://your-app.com/email-tracker/webhook/postmark` |

### AWS SES Setup

- [ ] Configure Laravel's SES mailer with your SES region and a verified sending identity. Enable the package's `ses` provider.
- [ ] Create standard SNS topics in your SES region and grant SES permission to publish to them.
- [ ] Subscribe the matching HTTPS webhook URLs. For a topic that carries several event types, use `/email-tracker/webhook/ses`.
- [ ] Publish bounce, complaint, and delivery events from your SES sending identity or configuration set. Keep SNS signature validation enabled.
- [ ] For identity notifications, enable **Include original email headers** if you need to match mail sent before the tracker stored provider IDs.
- [ ] Confirm each SNS subscription and send a test email through your SES mailer. Check that the tracker records the send and a delivery event.

The shipped config sends `X-SES-CONFIGURATION-SET` with the generated `{env}-ses-{region}` name when an SES region is configured. This also applies when an older published config lacks `configuration_set`. Use `legacy` to select that behavior explicitly. Set `providers.ses.configuration_set` to `''`, `false`, `'none'`, or `null` to omit the header. Any other string is used as the configuration-set name. The shipped config reads `EMAIL_TRACKER_SES_CONFIGURATION_SET`.

See [SES identity notifications](https://docs.aws.amazon.com/ses/latest/dg/configure-sns-notifications.html) and [SNS event destinations for SES configuration sets](https://docs.aws.amazon.com/ses/latest/dg/event-publishing-add-event-destination-sns.html).

```bash
# Example: Create SNS subscription via AWS CLI
aws sns subscribe \
  --topic-arn arn:aws:sns:us-east-1:123456789:ses-bounces \
  --protocol https \
  --notification-endpoint https://your-app.com/email-tracker/webhook/ses/bounce
```

### Resend Setup

1. Go to Resend Dashboard > Webhooks
2. Add a new webhook pointing to `https://your-app.com/email-tracker/webhook/resend`
3. Select events: `email.bounced`, `email.complained`, `email.delivered`
4. Copy the signing secret (starts with `whsec_`) to your `.env`

### Mailgun Setup

1. Go to Mailgun Dashboard > Sending > Webhooks
2. Add webhook URLs for Permanent Failures, Temporary Failures, and Delivered
3. Copy your webhook signing key to your `.env`

### SendGrid Setup

1. Go to SendGrid Dashboard > Settings > Mail Settings > Event Webhook
2. Set the HTTP POST URL to `https://your-app.com/email-tracker/webhook/sendgrid`
3. Select events: Bounced, Spam Reports, Delivered
4. Enable Event Webhook Security and copy the verification key

### Postmark Setup

1. Go to Postmark > Servers > Your Server > Webhooks
2. Add webhooks for Bounces, Spam Complaints, and Deliveries
3. Set the webhook URL and optionally configure Basic Auth for security

### Postal Setup

The Postal transport accepts optional `timeout`, `connect_timeout`, and `retries` settings. `timeout` sets the HTTP request timeout in seconds and defaults to 30. `connect_timeout` sets the connection timeout in seconds and defaults to 3. `retries` defaults to 2. A send is never retried if the message may have reached Postal.

1. In your Postal server dashboard, add a webhook at `https://your-app.com/email-tracker/webhook/postal`.
2. Enable `MessageDeliveryFailed`, `MessageBounced`, and `MessageHeld`. Enable `MessageSent` to track deliveries. Held events are acknowledged with `status: rejected` and leave bounce records untouched.
3. Set `providers.postal.public_key` in `config/email-tracker.php` to your Postal server's webhook signing public key. Use either PEM or the `p=` value from `postal default-dkim-record` without the prefix or trailing semicolon. The shipped config reads `POSTAL_WEBHOOK_PUBLIC_KEY`. The tracker uses the key to verify `X-Postal-Signature`. Configuring only the deprecated `webhook_key` causes Postal requests to be rejected. When both keys are absent, Postal follows `webhooks.allow_unsigned`.

See [Postal webhook events](https://docs.postalserver.io/developer/webhooks/) and [Postal’s webhook signing key notes](https://github.com/postalserver/postal/issues/432).

## Security Considerations

### Webhook Signature Validation

Each provider supports webhook verification.

| Provider  | Validation Method | Required Config |
|-----------|-------------------|-----------------|
| AWS SES   | SNS certificate validation | `sns_validator` (enabled by default) |
| Resend    | Svix HMAC-SHA256 | `webhook_secret` |
| Mailgun   | HMAC-SHA256 | `webhook_signing_key` |
| SendGrid  | ECDSA P-256 | `verification_key` |
| Postmark  | Header token or Basic Auth | `webhook_token` |
| Postal    | RSA signature | `public_key` |

SES validates SNS signatures by default. When an enabled built-in provider has no verification setting, the package logs a warning once per process in production and lists it in `php artisan about`. Set `webhooks.allow_unsigned` to `false` in `config/email-tracker.php` to reject requests the package cannot verify. The 1.x default is `true`. Configured verification runs in every environment.

### Protecting Webhook Routes

The webhook routes are public by default (no auth middleware). This is required because email providers need to access them. Security is provided through signature validation.

If you need additional protection, you can:

1. Configure IP allowlists in your web server (nginx/Apache)
2. Add custom middleware to `routes.middleware` in the config. It applies to the primary route group, including tracking and unsubscribe routes.

```php
// config/email-tracker.php
'routes' => [
    'middleware' => ['throttle:60,1'], // Rate limiting
],
```

### CSRF Protection

Webhook routes must be excluded from CSRF protection since they receive POST requests from external services. The package routes are loaded outside the `web` middleware group, but if your application applies CSRF middleware globally, you need to exclude the webhook routes.

Add the route exceptions in `bootstrap/app.php`.

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->validateCsrfTokens(except: [
        'email-tracker/webhook/*',
    ]);
})
```

## One-Click Unsubscribe (RFC 8058)

The package supports RFC 8058 compliant one-click unsubscribe headers, which are now required by Gmail, Yahoo, and other major email providers for bulk senders. This feature improves deliverability and helps you comply with sender requirements.

### How It Works

1. When enabled, the package adds `List-Unsubscribe` and `List-Unsubscribe-Post` headers to your emails
2. Email clients show an "Unsubscribe" button in their UI
3. When clicked, a POST request is sent to your app's signed unsubscribe endpoint
4. The package validates the signature and fires an `EmailUnsubscribeEvent`
5. **You handle the business logic** in your event listener

The package preserves any `List-Unsubscribe` header your message already supplies. Set `unsubscribe.get_shows_confirmation` to `true` to make browser visits to signed unsubscribe links show a confirmation page. Only POST requests fire the event with this option enabled. Email clients can still send the one-click POST directly.

### Enabling Unsubscribe Headers

#### Option 1: Global (All Tracked Emails)

```env
EMAIL_TRACKER_UNSUBSCRIBE_ENABLED=true
```

#### Option 2: Per-Email

```php
use R0bdiabl0\EmailTracker\Facades\EmailTracker;

EmailTracker::enableAllTracking()
    ->enableUnsubscribeHeaders()
    ->to('user@example.com')
    ->send(new NewsletterMail($user));
```

### Configuration

```php
// config/email-tracker.php
'unsubscribe' => [
    // Enable one-click unsubscribe headers globally
    'enabled' => env('EMAIL_TRACKER_UNSUBSCRIBE_ENABLED', false),

    // Optional: Include a mailto: fallback (some older clients prefer this)
    'mailto' => env('EMAIL_TRACKER_UNSUBSCRIBE_MAILTO'),

    // Signature expiration in hours (0 = no expiration)
    'signature_expiration' => env('EMAIL_TRACKER_UNSUBSCRIBE_EXPIRATION', 0),

    // Redirect URL after unsubscribe (null = return JSON response)
    'redirect_url' => env('EMAIL_TRACKER_UNSUBSCRIBE_REDIRECT'),

    'get_shows_confirmation' => false,
],
```

### Customizing the Unsubscribe URL

By default the package generates a non-expiring Laravel signed URL pointing at the
`email-tracker.unsubscribe` route. Set `unsubscribe.signature_expiration` above `0` to make those
links time-limited — not recommended, since a recipient who opens the email after the window can
no longer unsubscribe.

To use a completely different URL scheme (for example a persistent token URL that does not depend
on `APP_KEY`), bind your own implementation of `UnsubscribeUrlGenerator`:

```php
use R0bdiabl0\EmailTracker\Contracts\SentEmailContract;
use R0bdiabl0\EmailTracker\Contracts\UnsubscribeUrlGenerator;

// In a service provider's register() method:
$this->app->bind(UnsubscribeUrlGenerator::class, function () {
    return new class implements UnsubscribeUrlGenerator
    {
        public function generate(SentEmailContract $email): string
        {
            // Return whatever persistent URL your application uses.
            return route('my.unsubscribe', ['token' => /* your token for $email */]);
        }
    };
});
```

The package always owns the RFC 8058 header assembly (`List-Unsubscribe`, `List-Unsubscribe-Post`,
and the optional `mailto:` fallback) — you only supply the URL, so there is exactly one header path
and no risk of duplicate `List-Unsubscribe` headers.

### Handling Unsubscribe Events

Register a listener for the `EmailUnsubscribeEvent`:

```php
use R0bdiabl0\EmailTracker\Events\EmailUnsubscribeEvent;

// In EventServiceProvider
protected $listen = [
    EmailUnsubscribeEvent::class => [
        \App\Listeners\HandleUnsubscribe::class,
    ],
];
```

```php
namespace App\Listeners;

use R0bdiabl0\EmailTracker\Events\EmailUnsubscribeEvent;

class HandleUnsubscribe
{
    public function handle(EmailUnsubscribeEvent $event): void
    {
        $email = $event->email;
        $messageId = $event->messageId;
        $sentEmail = $event->sentEmail; // May be null

        // Update user preferences
        User::where('email', $email)
            ->update(['marketing_emails' => false]);

        // Or remove from specific mailing list based on batch
        if ($sentEmail && $sentEmail->batch) {
            MailingListSubscription::where('email', $email)
                ->where('list', $sentEmail->batch->name)
                ->delete();
        }

        Log::info("User unsubscribed", ['email' => $email]);
    }
}
```

### CSRF Protection

The unsubscribe endpoint needs to be excluded from CSRF protection (it receives POST requests from external email clients):

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->validateCsrfTokens(except: [
        'email-tracker/webhook/*',  // Adjust if using custom EMAIL_TRACKER_ROUTE_PREFIX
        'email-tracker/unsubscribe',
    ]);
})
```

> **Note:** If you configured a custom route prefix via `EMAIL_TRACKER_ROUTE_PREFIX`, update the CSRF exclusion paths accordingly.

### Security Recommendations

- **Rate Limiting:** Consider adding rate limiting middleware to your `HandleUnsubscribe` listener or at the route level to prevent abuse:
  ```php
  // In your event listener
  if (RateLimiter::tooManyAttempts('unsubscribe:' . $event->email, 5)) {
      Log::warning('Unsubscribe rate limit exceeded', ['email' => $event->email]);
      return;
  }
  RateLimiter::hit('unsubscribe:' . $event->email, 3600);
  ```
- **Signature Expiration:** For added security, set `signature_expiration` to expire unsubscribe links after a reasonable time (e.g., 720 hours / 30 days)

### What This Feature Does NOT Do

- Does NOT manage subscription lists - you define what "unsubscribe" means for your app
- Does NOT store unsubscribe preferences - you update your own user/subscription models
- Does NOT decide per-list vs global unsubscribe - your listener implements this logic

## Events

The package dispatches events for all tracking activities. Listen to these in your `EventServiceProvider`:

```php
use R0bdiabl0\EmailTracker\Events\EmailSentEvent;
use R0bdiabl0\EmailTracker\Events\EmailDeliveryEvent;
use R0bdiabl0\EmailTracker\Events\EmailBounceEvent;
use R0bdiabl0\EmailTracker\Events\EmailComplaintEvent;
use R0bdiabl0\EmailTracker\Events\EmailOpenEvent;
use R0bdiabl0\EmailTracker\Events\EmailLinkClickEvent;
use R0bdiabl0\EmailTracker\Events\EmailUnsubscribeEvent;

protected $listen = [
    EmailBounceEvent::class => [
        \App\Listeners\HandleEmailBounce::class,
    ],
    EmailComplaintEvent::class => [
        \App\Listeners\HandleEmailComplaint::class,
    ],
    EmailUnsubscribeEvent::class => [
        \App\Listeners\HandleUnsubscribe::class,
    ],
];
```

### Example Listener

```php
namespace App\Listeners;

use R0bdiabl0\EmailTracker\Events\EmailBounceEvent;

class HandleEmailBounce
{
    public function handle(EmailBounceEvent $event): void
    {
        $bounce = $event->emailBounce;
        $email = $bounce->email;
        $type = $bounce->type; // 'Permanent' or 'Transient'
        $metadata = $bounce->metadata; // Raw webhook payload

        if ($type === 'Permanent') {
            // Mark user as having invalid email
            User::where('email', $email)->update(['email_valid' => false]);
        }

        // Access provider-specific diagnostic information from metadata
        // For SES: $metadata['bounce']['bouncedRecipients'][0]['diagnosticCode']
        // For Mailgun: $metadata['event-data']['delivery-status']['message']
        // For SendGrid: $metadata['reason']
        $diagnosticCode = $this->extractDiagnosticCode($metadata, $bounce->provider);

        // Log for monitoring
        Log::warning("Email bounced", [
            'email' => $email,
            'type' => $type,
            'provider' => $bounce->provider,
            'diagnostic_code' => $diagnosticCode,
        ]);
    }

    private function extractDiagnosticCode(?array $metadata, string $provider): ?string
    {
        if (!$metadata) {
            return null;
        }

        return match ($provider) {
            'ses' => $metadata['bounce']['bouncedRecipients'][0]['diagnosticCode'] ?? null,
            'mailgun' => $metadata['event-data']['delivery-status']['message'] ?? null,
            'sendgrid' => $metadata['reason'] ?? null,
            'postmark' => $metadata['Description'] ?? null,
            default => null,
        };
    }
}
```

## Suppression (Bounce Management)

Automatically skip sending to bounced or complained addresses. This is disabled by default - enable it to protect your sender reputation:

```php
// config/email-tracker.php
'suppression' => [
    'skip_bounced' => true,    // Skip permanently bounced addresses
    'skip_complained' => true, // Skip addresses that filed complaints
],
```

When enabled, suppression works automatically across all sending methods:
- `EmailTracker::send()` facade
- `TracksWithEmail` trait on Mailables
- `EmailTrackerChannel` for Notifications

If a suppressed address is detected, an `AddressSuppressedException` is thrown with the email and reason.

### Manual Suppression Checking

You can also check suppression manually:

```php
use R0bdiabl0\EmailTracker\Services\EmailValidator;

// Check if email should be blocked
if (EmailValidator::shouldBlock('user@example.com')) {
    return; // Don't send
}

// Get specific counts
$bounceCount = EmailValidator::getBounceCount('user@example.com');
$hasComplaint = EmailValidator::hasComplaint('user@example.com');

// Filter a list of emails
$validEmails = EmailValidator::filterBlockedEmails($emailList);
```

## Database Schema

The package creates the following tables (with optional prefix):

### sent_emails

| Column | Type | Description |
|--------|------|-------------|
| id | bigint | Primary key |
| provider | string | Email provider (ses, resend, etc.) |
| message_id | string | Original Message-ID generated by the tracker |
| provider_message_id | nullable string | Indexed ID returned by the provider or transport, when available |
| email | string | Recipient email address |
| batch_id | bigint | Optional batch reference |
| sent_at | timestamp | When email was sent |
| delivered_at | timestamp | When delivery was confirmed |
| bounce_tracking | boolean | Whether bounce tracking is enabled |
| complaint_tracking | boolean | Whether complaint tracking is enabled |
| delivery_tracking | boolean | Whether delivery tracking is enabled |

### email_bounces

| Column | Type | Description |
|--------|------|-------------|
| id | bigint | Primary key |
| provider | string | Email provider |
| sent_email_id | bigint | Reference to sent email |
| type | string | Bounce type (Permanent/Transient) |
| email | string | Bounced email address |
| bounced_at | timestamp | When bounce occurred |
| metadata | json | Raw webhook payload (for diagnostic details) |

### email_complaints

| Column | Type | Description |
|--------|------|-------------|
| id | bigint | Primary key |
| provider | string | Email provider |
| sent_email_id | bigint | Reference to sent email |
| type | string | Complaint type (spam, etc.) |
| email | string | Complaining email address |
| complained_at | timestamp | When complaint occurred |
| metadata | json | Raw webhook payload (for diagnostic details) |

### email_opens

| Column | Type | Description |
|--------|------|-------------|
| id | bigint | Primary key |
| sent_email_id | bigint | Reference to sent email |
| beacon_identifier | string | Unique identifier for tracking pixel |
| opened_at | timestamp | When email was opened |

### email_links

| Column | Type | Description |
|--------|------|-------------|
| id | bigint | Primary key |
| sent_email_id | bigint | Reference to sent email |
| link_identifier | string | Unique identifier for link tracking |
| original_url | text | Original link URL |
| clicked | boolean | Whether link has been clicked |
| click_count | integer | Number of clicks |

### batches

| Column | Type | Description |
|--------|------|-------------|
| id | bigint | Primary key |
| name | string | Batch identifier |

### Metadata Storage Considerations

The `metadata` column in `email_bounces` and `email_complaints` tables can store raw webhook payloads from email providers. This provides valuable diagnostic information but is **disabled by default**.

**Configuration:**

```env
# Enable metadata storage (default: false)
EMAIL_TRACKER_STORE_METADATA=true
```

**Important:** Even when `store_metadata` is `false`, the raw webhook payload is still available in event listeners via the `metadata` property. This allows you to process diagnostic information in real-time without persisting it to the database.

```php
// In your event listener - metadata is ALWAYS available
public function handle(EmailBounceEvent $event): void
{
    $metadata = $event->emailBounce->metadata; // Available regardless of store_metadata config
    $diagnosticCode = $metadata['bounce']['bouncedRecipients'][0]['diagnosticCode'] ?? null;

    // Process in real-time...
}
```

**When to enable persistent storage:**
- You need to analyze bounce/complaint patterns historically
- You want to debug delivery issues after the fact
- You're building reporting dashboards that query metadata
- You don't have real-time event listeners processing webhooks

**When to keep disabled (default):**
- You process events in real-time via listeners
- You store relevant data in your own application tables
- You want to minimize database storage
- You have PII concerns about storing raw payloads

**What metadata contains:**
- Full webhook payload from the email provider
- SMTP error codes and diagnostic messages
- Email addresses and timestamps
- Provider-specific debugging information

**Storage considerations:**
- Payloads vary by provider (typically 1-5 KB per record)
- High-volume senders should monitor database growth
- Consider implementing a cleanup job for old records

**Privacy considerations:**
- Metadata may contain email addresses (PII)
- Apply appropriate data retention policies
- Ensure database access controls are in place

**Example cleanup job:**
```php
// Delete bounce/complaint records older than 90 days
EmailBounce::where('bounced_at', '<', now()->subDays(90))->delete();
EmailComplaint::where('complained_at', '<', now()->subDays(90))->delete();
```

## Querying Data

```php
use R0bdiabl0\EmailTracker\Models\SentEmail;
use R0bdiabl0\EmailTracker\Models\Batch;

// Get all bounced emails
$bounced = SentEmail::bounced()->get();

// Get all emails that received complaints
$complained = SentEmail::complained()->get();

// Get emails by provider
$sesEmails = SentEmail::forProvider('ses')->get();

// Get delivered emails
$delivered = SentEmail::delivered()->get();

// Get emails for a specific address
$userEmails = SentEmail::forEmail('user@example.com')->get();

// Get batch with all emails
$batch = Batch::where('name', 'campaign-2024')->with('sentEmails')->first();

// Check if specific email bounced
$email = SentEmail::where('message_id', $messageId)->first();
if ($email->wasBounced()) {
    // Handle bounce
}
```

## Migrating from juhasev/laravel-ses

If you're migrating from `juhasev/laravel-ses`:

```bash
# Preview what will change
php artisan email-tracker:migrate-from-ses --dry-run

# Run migration with table backup
php artisan email-tracker:migrate-from-ses --backup

# Also update namespaces in your code
php artisan email-tracker:migrate-from-ses --backup --update-code
```

The migration will:
- Rename tables (remove `laravel_ses_` prefix)
- Add `provider` column with default `'ses'`
- Output new webhook URLs for AWS SNS configuration

### Backwards Compatibility

The `SesMail` facade is aliased to `EmailTracker`:

```php
// Still works!
SesMail::enableAllTracking()->to($email)->send($mailable);
```

Enable legacy routes to keep old webhook URLs working:

```env
EMAIL_TRACKER_LEGACY_ROUTES=true
```

## Admin Panel Plugins

### Filament Plugin

For **Filament v3/v4** users, install the companion plugin for dashboard widgets, statistics, and resource pages:

```bash
composer require r0bdiabl0/laravel-email-tracker-filament
```

Features:
- **Dashboard Widgets** - Stats overview, delivery charts, health scores, recent activity
- **Resource Pages** - Browse, search, and filter sent emails, bounces, and complaints
- **Statistics Service** - Query aggregated stats for custom integrations

Register in your Filament panel provider:

```php
use R0bdiabl0\EmailTrackerFilament\EmailTrackerFilamentPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            EmailTrackerFilamentPlugin::make(),
        ]);
}
```

See [r0bdiabl0/laravel-email-tracker-filament](https://github.com/r0bdiabl0/laravel-email-tracker-filament) for full documentation.

### Nova Plugin

For **Laravel Nova v4/v5** users, install the companion plugin for resource management:

```bash
composer require r0bdiabl0/laravel-email-tracker-nova
```

Features:
- **Sent Emails Resource** - Browse, search, filter by provider and status
- **Bounces Resource** - View bounce records with type badges
- **Complaints Resource** - Track spam complaints
- **Read-Only** - Safe viewing without accidental modifications

The resources are auto-registered. See [r0bdiabl0/laravel-email-tracker-nova](https://github.com/r0bdiabl0/laravel-email-tracker-nova) for customization options.

## Laravel Boost AI Integration

This package includes [Laravel Boost](https://github.com/laravelboost/boost) AI guidelines and skills to help AI assistants generate correct code for your email tracking implementation.

When you run `php artisan boost:install` in your Laravel application, Boost automatically loads:

- **AI Guidelines** - Package overview, API examples, and configuration reference
- **Skills** - Interactive commands for common tasks:
  - `/send-tracked-email` - Send emails with tracking, batches, and unsubscribe headers
  - `/handle-email-events` - Create event listeners for bounces, complaints, opens, clicks
  - `/create-email-provider` - Build custom provider integrations
  - `/setup-suppression` - Configure bounce management

No additional configuration required - Boost discovers the package's AI resources automatically.

## Extending

### Custom Providers

This package is fully extensible. You can add support for any email provider by implementing your own webhook handler.

**Step 1: Create your provider class**

Extend `AbstractProvider` which implements `EmailProviderInterface`:

```php
namespace App\EmailProviders;

use Carbon\Carbon;
use Illuminate\Http\Request;
use R0bdiabl0\EmailTracker\DataTransferObjects\EmailEventData;
use R0bdiabl0\EmailTracker\Enums\EmailEventType;
use R0bdiabl0\EmailTracker\Providers\AbstractProvider;
use Symfony\Component\HttpFoundation\Response;

class CustomSmtpProvider extends AbstractProvider
{
    /**
     * Unique provider name (used in routes and database).
     */
    public function getName(): string
    {
        return 'custom-smtp';
    }

    /**
     * Handle incoming webhook from your email provider.
     */
    public function handleWebhook(Request $request, ?string $event = null): Response
    {
        $this->logRawPayload($request);

        // Validate webhook signature
        if (! $this->validateSignature($request)) {
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $payload = $request->all();
        $eventType = $payload['event_type'] ?? 'unknown';

        // Parse into standardized format
        $data = $this->parsePayload($payload);

        // Route to appropriate handler based on event type
        // The base class helpers expect EmailEventData objects
        return match ($eventType) {
            'bounce' => $this->processBounceEvent($data),
            'complaint' => $this->processComplaintEvent($data),
            'delivered' => $this->processDeliveryEvent($data),
            default => response()->json(['success' => true]),
        };
    }

    /**
     * Parse webhook payload into standardized EmailEventData.
     */
    public function parsePayload(array $payload): EmailEventData
    {
        return new EmailEventData(
            messageId: $payload['message_id'] ?? '',
            email: $payload['recipient'] ?? '',
            provider: $this->getName(),
            eventType: $this->mapEventType($payload['event_type'] ?? ''),
            timestamp: isset($payload['timestamp'])
                ? Carbon::parse($payload['timestamp'])
                : null,
            bounceType: $payload['bounce_type'] ?? null,
            metadata: $payload,
        );
    }

    /**
     * Validate webhook signature/authenticity.
     */
    public function validateSignature(Request $request): bool
    {
        $secret = $this->getConfig('webhook_secret');

        if (! $secret) {
            return true; // Skip validation if no secret configured
        }

        $signature = $request->header('X-Custom-Signature');
        $expectedSignature = hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expectedSignature, $signature ?? '');
    }

    /**
     * Map provider event types to EmailEventType enum.
     */
    protected function mapEventType(string $event): EmailEventType
    {
        return match ($event) {
            'bounce' => EmailEventType::Bounced,
            'complaint' => EmailEventType::Complained,
            'delivered' => EmailEventType::Delivered,
            'opened' => EmailEventType::Opened,
            'clicked' => EmailEventType::Clicked,
            default => EmailEventType::Sent,
        };
    }
}
```

**Step 2: Register your provider**

In your `AppServiceProvider` or a dedicated service provider:

```php
use R0bdiabl0\EmailTracker\Facades\EmailTracker;
use App\EmailProviders\CustomSmtpProvider;

public function boot(): void
{
    EmailTracker::registerProvider('custom-smtp', CustomSmtpProvider::class);
}
```

**Step 3: Add configuration** (optional)

```php
// config/email-tracker.php
'providers' => [
    // ... built-in providers ...

    'custom-smtp' => [
        'enabled' => env('EMAIL_TRACKER_CUSTOM_SMTP_ENABLED', true),
        'webhook_secret' => env('EMAIL_TRACKER_CUSTOM_SMTP_SECRET'),
    ],
],
```

**Step 4: Configure webhooks in your email provider**

Your custom provider's webhook endpoint is automatically registered at:
```
POST https://your-app.com/email-tracker/webhook/custom-smtp
```

Configure this URL in your email provider's dashboard/settings:

1. **Set the webhook URL** to `https://your-app.com/email-tracker/webhook/custom-smtp`
2. **Select event types** to receive (bounces, complaints, deliveries, opens, clicks)
3. **Configure authentication** - if your provider supports webhook signing:
   - Copy the signing secret/key from your provider
   - Add it to your `.env`: `EMAIL_TRACKER_CUSTOM_SMTP_SECRET=your-secret-here`
4. **Test the webhook** - most providers have a "send test" feature

The package handles routing automatically - any POST request to `/email-tracker/webhook/{provider-name}` will be routed to your provider's `handleWebhook()` method.

### AbstractProvider Helper Methods

The `AbstractProvider` base class provides useful helper methods:

```php
// Logging (respects EMAIL_TRACKER_DEBUG setting)
$this->logDebug('Processing event');
$this->logError('Failed to process');
$this->logInfo('Event received');
$this->logRawPayload($request); // Log full webhook payload

// Configuration access
$secret = $this->getConfig('webhook_secret');

// Event processing helpers - pass an EmailEventData object
// These create database records and fire events automatically
$data = $this->parsePayload($payload);  // You implement this
$this->processBounceEvent($data);       // Creates EmailBounce record
$this->processComplaintEvent($data);    // Creates EmailComplaint record
$this->processDeliveryEvent($data);     // Updates SentEmail.delivered_at
```

**Example using the helper methods in your handleWebhook():**

```php
public function handleWebhook(Request $request, ?string $event = null): Response
{
    $this->logRawPayload($request);

    if (! $this->validateSignature($request)) {
        return response()->json(['error' => 'Invalid signature'], 403);
    }

    $payload = $request->all();
    $eventType = $payload['event_type'] ?? 'unknown';

    // Parse into standardized format
    $data = $this->parsePayload($payload);

    // Use base class event processors
    return match ($eventType) {
        'bounce' => $this->processBounceEvent($data),
        'complaint' => $this->processComplaintEvent($data),
        'delivered' => $this->processDeliveryEvent($data),
        default => response()->json(['success' => true]),
    };
}
```

### Custom Models

Override default models:

```php
// config/email-tracker.php
'models' => [
    'sent_email' => \App\Models\TrackedEmail::class,
    'email_bounce' => \App\Models\CustomBounce::class,
    // ...
],
```

Your custom model should extend the package model or implement the contract:

```php
namespace App\Models;

use R0bdiabl0\EmailTracker\Models\SentEmail as BaseSentEmail;

class TrackedEmail extends BaseSentEmail
{
    // Add custom methods or relationships
    public function user()
    {
        return $this->belongsTo(User::class, 'email', 'email');
    }
}
```

## Testing

### Testing with `EmailTracker::fake()`

Call `EmailTracker::fake()` before exercising code that sends through the tracker. It records sends and queued mail without contacting a mail transport. Assertion callbacks receive the submitted mailable, view name, or view array.

```php
use R0bdiabl0\EmailTracker\Facades\EmailTracker;

$tracker = EmailTracker::fake();
$tracker->assertNothingSent();

EmailTracker::to('user@example.com')->send(new WelcomeMail($user));

$tracker->assertSent(fn ($mail) => $mail instanceof WelcomeMail && $mail->hasTo('user@example.com'));
$tracker->assertNotSent(fn ($mail) => $mail instanceof WelcomeMail && $mail->hasTo('other@example.com'));
$tracker->assertSentCount(1);
```

To run the package's own checks:

```bash
# Run tests
composer test

# Run with coverage
composer test-coverage

# Static analysis
composer analyse

# Code formatting
composer format
```

## Troubleshooting

### Webhooks not receiving data

1. Verify the webhook URL is accessible from the internet
2. Check your web server logs for incoming requests
3. Enable debug logging: `EMAIL_TRACKER_DEBUG=true`
4. Verify signature validation secrets are correct
5. Check Laravel logs for validation errors

### Open tracking not working

1. Open tracking requires HTML emails (not plain text)
2. Many email clients block tracking pixels by default
3. Gmail, Apple Mail, and others may proxy images
4. Consider open tracking as approximate data only

### Message IDs not matching

The tracker stores the original `message_id` and the provider's `provider_message_id` when available. Webhooks use the provider ID first and fall back to the original ID when the payload includes it.

## Contributing

Contributions are welcome! Please feel free to submit a Pull Request.

1. Fork the repository
2. Create a feature branch
3. Make your changes with tests
4. Run `composer test` and `composer analyse`
5. Submit a pull request

For bugs and feature requests, please [open an issue](https://github.com/r0bdiabl0/laravel-email-tracker/issues).

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.

## Credits

- [Robert Pettique](https://github.com/r0bdiabl0) - Author and maintainer
- Based on the excellent work from [juhasev/laravel-ses](https://github.com/juhasev/laravel-ses)
