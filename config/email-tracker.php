<?php

declare(strict_types=1);

use R0bdiabl0\EmailTracker\Models\Batch;
use R0bdiabl0\EmailTracker\Models\EmailBounce;
use R0bdiabl0\EmailTracker\Models\EmailComplaint;
use R0bdiabl0\EmailTracker\Models\EmailLink;
use R0bdiabl0\EmailTracker\Models\EmailOpen;
use R0bdiabl0\EmailTracker\Models\SentEmail;
use R0bdiabl0\EmailTracker\Providers\MailgunProvider;
use R0bdiabl0\EmailTracker\Providers\PostalProvider;
use R0bdiabl0\EmailTracker\Providers\PostmarkProvider;
use R0bdiabl0\EmailTracker\Providers\ResendProvider;
use R0bdiabl0\EmailTracker\Providers\SendgridProvider;
use R0bdiabl0\EmailTracker\Providers\SesProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Table Prefix
    |--------------------------------------------------------------------------
    |
    | Set a prefix for all email tracker database tables. Leave empty for no
    | prefix. This allows you to customize table names to avoid conflicts
    | with existing tables or to match your naming conventions.
    |
    | Examples:
    | - '' (empty) -> sent_emails, email_bounces, etc.
    | - 'tracker' -> tracker_sent_emails, tracker_email_bounces, etc.
    | - 'mail' -> mail_sent_emails, mail_email_bounces, etc.
    |
    */

    'table_prefix' => env('EMAIL_TRACKER_TABLE_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Default Provider
    |--------------------------------------------------------------------------
    |
    | The default email provider to use when not explicitly specified.
    | This should match one of the enabled providers below.
    |
    */

    'default_provider' => env('EMAIL_TRACKER_DEFAULT_PROVIDER', 'ses'),

    /*
    |--------------------------------------------------------------------------
    | Email Providers
    |--------------------------------------------------------------------------
    |
    | Configure your email service providers. Each provider can have its own
    | settings and webhook handler. Enable only the providers you use.
    |
    */

    'providers' => [

        'ses' => [
            'enabled' => env('EMAIL_TRACKER_SES_ENABLED', true),
            'handler' => SesProvider::class,

            // AWS SNS signature validation (recommended for production)
            'sns_validator' => env('EMAIL_TRACKER_SNS_VALIDATOR', true),
            // Use legacy or a configuration-set name. Use none to omit the header.
            'configuration_set' => env('EMAIL_TRACKER_SES_CONFIGURATION_SET', 'legacy'),
        ],

        'resend' => [
            'enabled' => env('EMAIL_TRACKER_RESEND_ENABLED', false),
            'handler' => ResendProvider::class,

            // Resend webhook signing secret
            'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
        ],

        'postal' => [
            'enabled' => env('EMAIL_TRACKER_POSTAL_ENABLED', false),
            'handler' => PostalProvider::class,

            'public_key' => env('POSTAL_WEBHOOK_PUBLIC_KEY'),

            // Deprecated. Set public_key to verify signatures. Postal webhooks with only webhook_key are rejected.
            'webhook_key' => env('POSTAL_WEBHOOK_KEY'),
        ],

        'mailgun' => [
            'enabled' => env('EMAIL_TRACKER_MAILGUN_ENABLED', false),
            'handler' => MailgunProvider::class,

            // Mailgun webhook signing key
            'webhook_signing_key' => env('MAILGUN_WEBHOOK_SIGNING_KEY'),
        ],

        'sendgrid' => [
            'enabled' => env('EMAIL_TRACKER_SENDGRID_ENABLED', false),
            'handler' => SendgridProvider::class,

            // SendGrid Event Webhook verification key
            'verification_key' => env('SENDGRID_VERIFICATION_KEY'),
        ],

        'postmark' => [
            'enabled' => env('EMAIL_TRACKER_POSTMARK_ENABLED', false),
            'handler' => PostmarkProvider::class,

            // Postmark webhook token
            'webhook_token' => env('POSTMARK_WEBHOOK_TOKEN'),
        ],

    ],

    'webhooks' => [
        // Preserve unsigned webhook handling if a provider has no verification setting.
        'allow_unsigned' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | One-Click Unsubscribe (RFC 8058)
    |--------------------------------------------------------------------------
    |
    | Enable RFC 8058 compliant one-click unsubscribe headers for improved
    | email deliverability. Gmail, Yahoo, and other major providers require
    | this for bulk senders.
    |
    | When enabled, List-Unsubscribe and List-Unsubscribe-Post headers are
    | added to tracked emails. The package provides a signed URL endpoint
    | that fires an EmailUnsubscribeEvent - you handle the business logic
    | in your event listener.
    |
    | Note: This feature handles the RFC compliance (headers, signed URLs,
    | endpoint). Your application must handle the actual unsubscribe logic
    | by listening to the EmailUnsubscribeEvent.
    |
    */

    'unsubscribe' => [
        // Enable one-click unsubscribe headers
        'enabled' => env('EMAIL_TRACKER_UNSUBSCRIBE_ENABLED', false),

        // Optional: Include a mailto: unsubscribe fallback (some clients prefer this)
        // Format: your-unsubscribe@example.com or null to disable
        'mailto' => env('EMAIL_TRACKER_UNSUBSCRIBE_MAILTO'),

        // Signature expiration in hours (0 = no expiration)
        'signature_expiration' => env('EMAIL_TRACKER_UNSUBSCRIBE_EXPIRATION', 0),

        // Redirect URL after unsubscribe (null = return JSON response)
        'redirect_url' => env('EMAIL_TRACKER_UNSUBSCRIBE_REDIRECT'),

        // Show a confirmation form for GET and process unsubscribe requests on POST.
        'get_shows_confirmation' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Suppression / Bounce Management
    |--------------------------------------------------------------------------
    |
    | Configure automatic suppression to skip sending to problematic addresses.
    | Disabled by default. Enable in production to protect sender reputation.
    |
    */

    'suppression' => [
        // Automatically skip emails to addresses that have bounced
        'skip_bounced' => env('EMAIL_TRACKER_SKIP_BOUNCED', false),

        // Automatically skip emails to addresses that have complained (spam)
        'skip_complained' => env('EMAIL_TRACKER_SKIP_COMPLAINED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metadata Storage
    |--------------------------------------------------------------------------
    |
    | When enabled, raw webhook payloads are stored in the metadata column of
    | email_bounces and email_complaints tables. This provides detailed
    | diagnostic information (SMTP error codes, IP blocks, etc.).
    |
    | Disable if:
    | - You process webhooks in real-time via event listeners
    | - You store raw payloads in your own tables
    | - You want to minimize database storage
    |
    | Note: Even when disabled, metadata is still available in real-time via
    | the EmailBounceEvent and EmailComplaintEvent - it's just not persisted.
    |
    */

    'store_metadata' => env('EMAIL_TRACKER_STORE_METADATA', false),

    /*
    |--------------------------------------------------------------------------
    | Route Configuration
    |--------------------------------------------------------------------------
    |
    | Configure the routes for webhook endpoints and tracking pixels/links.
    |
    */

    'routes' => [
        // Enable or disable route registration
        'enabled' => env('EMAIL_TRACKER_ROUTES_ENABLED', true),

        // Route prefix for all email tracker routes
        'prefix' => env('EMAIL_TRACKER_ROUTE_PREFIX', 'email-tracker'),

        // Middleware for the package's primary route group.
        'middleware' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy Routes (Backwards Compatibility)
    |--------------------------------------------------------------------------
    |
    | Enable legacy route paths for backwards compatibility with
    | juhasev/laravel-ses. This registers additional routes using the old
    | URL patterns alongside the new ones.
    |
    */

    'legacy_routes' => [
        'enabled' => env('EMAIL_TRACKER_LEGACY_ROUTES', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Debug Mode
    |--------------------------------------------------------------------------
    |
    | Enable debug mode for detailed logging. Useful during development
    | and troubleshooting. Disable in production.
    |
    */

    'debug' => env('EMAIL_TRACKER_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Log Prefix
    |--------------------------------------------------------------------------
    |
    | Prefix for all log messages from this package.
    |
    */

    'log_prefix' => env('EMAIL_TRACKER_LOG_PREFIX', 'EMAIL-TRACKER'),

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | Override the default models used by the package. You can extend the
    | default models and specify your custom classes here.
    |
    */

    'models' => [
        'batch' => Batch::class,
        'sent_email' => SentEmail::class,
        'email_bounce' => EmailBounce::class,
        'email_complaint' => EmailComplaint::class,
        'email_link' => EmailLink::class,
        'email_open' => EmailOpen::class,
    ],

];
