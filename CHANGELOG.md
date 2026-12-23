# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.9.1] - 2026-12-23

### Fixed

- Prevented duplicate Postal sends after a read timeout and added a connection timeout.

### Changed

- Reduced Composer download size by excluding development files.

## [1.9.0] - 2026-12-23

### Added

- `EmailTracker::fresh()` starts a mailer with the configured defaults. `EmailTracker::fake()` records sends for test assertions.
- Signed unsubscribe links can show a confirmation page before a recipient unsubscribes.
- Production logs and `php artisan about` flag enabled webhook providers with missing verification settings. Applications can opt into rejecting unsigned requests.
- Postal and Resend mailers support an HTTP timeout in seconds, with a default of 30.
- Links can opt out of click tracking with `data-email-tracker="off"`.

### Fixed

- Isolated tracking options between queue jobs and Octane requests.
- Queued and delayed mail retains tracking settings, the batch, and the selected provider.
- Queued mail keeps the mailable's queue group and deduplication id.
- The notification channel sends and tracks Laravel `MailMessage` notifications.
- Existing `List-Unsubscribe` headers and signed click destinations are preserved.

## [1.8.0] - 2026-12-23

### Added

- Added an indexed provider message ID so webhook events can match sent emails by provider ID, with existing Message-ID fallbacks preserved.
- SES configuration-set headers are configurable, with existing 1.x behavior kept by default. Version 2.0 will default to omitting the header.
- CI tests Laravel 12 and 13 on supported PHP versions.

### Fixed

- Postal now processes delivery failures, bounces, and held messages from its webhook envelope, and verifies signatures with the configured public key.
- Postal rejects webhooks when only `webhook_key` is configured. Recent unmatched bounce and delivery events return a retryable response.
- An accepted send still succeeds if the provider message ID cannot be saved.
- Resolved the outstanding PHPStan level 5 errors.

## [1.7.0] - 2026-05-20

### Added
- Pluggable unsubscribe URL generation via the new `UnsubscribeUrlGenerator` contract. Bind your
  own implementation in a service provider to use a custom unsubscribe URL scheme; the package
  retains ownership of RFC 8058 header assembly, so there is always a single `List-Unsubscribe`
  header path.

### Changed
- The signed-URL behavior now lives in `SignedUnsubscribeUrlGenerator` (the default binding).
  Behavior is unchanged for existing consumers — non-expiring signed URLs by default, time-limited
  when `unsubscribe.signature_expiration` is greater than `0`.

## [1.6.1] - 2026-02-02

### Fixed
- Fixed SES webhook message ID mismatch where bounces/complaints/deliveries weren't being processed
- SES provider now checks original Message-ID header as fallback when AWS's assigned messageId doesn't match stored records
- Fixed breaking change for users who haven't run the metadata migration
- Metadata column is now only included in insert queries when `store_metadata` is enabled

## [1.6.0] - 2026-02-02

### Added
- Added Laravel Boost AI integration with guidelines and skills
- AI Guidelines (`resources/boost/guidelines/core.blade.php`) provide package overview and code examples
- Four AI Skills for common tasks:
  - `/send-tracked-email` - Send emails with tracking, batches, and unsubscribe headers
  - `/handle-email-events` - Create event listeners for bounces, complaints, opens, clicks
  - `/create-email-provider` - Build custom provider integrations
  - `/setup-suppression` - Configure bounce management
- Skills are automatically installed when users run `php artisan boost:install`

## [1.5.2] - 2026-02-02

### Fixed
- Fixed breaking change for users who haven't run the metadata migration
- Metadata column is now only included in insert queries when `store_metadata` is enabled
- Users without the metadata column can now use the package without errors

## [1.5.1] - 2026-02-02

### Fixed
- Fixed SES webhook message ID mismatch where bounces/complaints/deliveries weren't being processed
- SES provider now checks original Message-ID header as fallback when AWS's assigned messageId doesn't match stored records
- This fixes tracking for emails sent through the package's TrackedMailer which sets a custom Message-ID header

## [1.5.0] - 2026-02-02

### Added
- Added `metadata` JSON column to `email_bounces` and `email_complaints` tables
- Added `store_metadata` config option (default: `false`) to control whether raw webhook payloads are persisted to the database
- All providers (SES, Resend, Postal, Mailgun, SendGrid, Postmark) support metadata storage
- Metadata is always available in event listeners (via `$event->emailBounce->metadata`) regardless of the `store_metadata` setting
- Enables detection of IP blocks, connection failures, and detailed SMTP error codes from the raw provider data

### Changed
- Metadata storage is now opt-in (disabled by default) to minimize database storage for high-volume senders
- Real-time event processing is now the recommended approach for handling diagnostic information

### Upgrade Notes
Existing users must republish and run migrations to add the new `metadata` column:

```bash
php artisan vendor:publish --tag=email-tracker-migrations
php artisan migrate
```

The migration is safe for existing installations - it only adds the new nullable column without affecting existing data.

To enable persistent metadata storage, add to your `.env`:

```env
EMAIL_TRACKER_STORE_METADATA=true
```

**Note:** Even without enabling storage, metadata is available in your event listeners for real-time processing.

## [1.4.5] - 2026-01-22

### Added
- Added `postal/postal` and `resend/resend-php` as dev dependencies for testing
- Added unit tests for `PostalTransport` and `ResendTransport` to catch SDK compatibility issues

## [1.4.4] - 2026-01-22

### Fixed
- Fixed Postal SDK namespace for v2.0 compatibility - use `Postal\Send\Message` instead of deprecated `Postal\SendMessage`
- Improved Postal SDK detection with clearer error message when `postal/postal` package is not installed

## [1.4.3] - 2026-01-22

### Fixed
- Fixed Postal transport config key conflict with Laravel's DSN URL parsing - use `server_url` or `host` instead of `url` in mail config

### Changed
- Postal transport now reads from `server_url` or `host` config keys (not `url`) to avoid Laravel's MailManager overwriting the transport driver

### Migration Notes
If you have Postal mailers configured with `url`, rename to `server_url`:

```php
// Before (broken)
'postal' => [
    'transport' => 'postal',
    'url' => env('POSTAL_URL'),  // Laravel parses this as DSN
    'key' => env('POSTAL_API_KEY'),
],

// After (fixed)
'postal' => [
    'transport' => 'postal',
    'server_url' => env('POSTAL_URL'),  // Renamed to avoid DSN parsing
    'key' => env('POSTAL_API_KEY'),
],
```

## [1.4.2] - 2026-01-22

### Fixed
- Fixed transport switching bug where failed mailer lookups would retain the previous request's transport instead of restoring the default, causing emails to be sent via the wrong provider
- Added error context logging when mailer initialization fails for easier debugging

## [1.4.1] - 2026-01-20

### Fixed
- Fixed type mismatch in `TrackedMailer::sendSymfonyMessage()` - now properly wraps Symfony's `SentMessage` in Laravel's `Illuminate\Mail\SentMessage`

## [1.4.0] - 2026-01-20

### Added
- **Resend and Postal API transports** - Emails now flow through `TrackedMailer` for all providers
- `ResendTransport` - Symfony transport for Resend HTTP API
- `PostalTransport` - Symfony transport for Postal HTTP API
- Automatic transport switching when using `EmailTracker::provider('resend')` or `provider('postal')`
- Full tracking support (opens, clicks, bounces, complaints) for Resend and Postal
- List-Unsubscribe headers now work for all providers (not just SES)

### Changed
- `provider()` method now switches the underlying transport to use the provider's API
- Resend and Postal emails get the same tracking features as SES (message tracking, headers, suppression)

### Migration Notes
To use Resend or Postal with full tracking support, configure them in your `config/mail.php`:

```php
'mailers' => [
    'resend' => [
        'transport' => 'resend',
        'key' => env('RESEND_API_KEY'),
    ],
    'postal' => [
        'transport' => 'postal',
        'server_url' => env('POSTAL_URL'),  // Use server_url, not url
        'key' => env('POSTAL_API_KEY'),
    ],
],
```

Then use the package normally:
```php
EmailTracker::provider('resend')->enableAllTracking()->to($user)->send($mailable);
```

## [1.3.2] - 2026-01-20

### Fixed
- Link tracking no longer converts `tel:` and `mailto:` links to tracking URLs
- LinkController now allows `tel:` and `mailto:` redirects for backwards compatibility with existing tracked links

## [1.3.1] - 2026-01-19

### Fixed
- Suppression now works when sending Mailables directly (was bypassed in v1.3.0)
- Provider is now passed correctly when checking suppression in `TracksWithEmail` trait

### Added
- `EmailValidator::isSuppressionEnabled()` helper method
- `EmailValidator::getBlockReason()` for efficient single-query suppression checks

### Changed
- Reduced duplicate database queries when checking suppression (2-4 queries down to 1-2)

## [1.3.0] - 2026-01-19

### Added
- Suppression now works automatically across all sending methods (Facade, TracksWithEmail trait, EmailTrackerChannel)
- `AddressSuppressedException` thrown when sending to suppressed addresses
- Better suppression reason reporting (permanent bounce, spam complaint)

### Changed
- Renamed config key `validation` to `suppression` for clarity
- Updated terminology from "validation" to "suppression" throughout codebase and documentation

### Removed
- Unused `tracking.*` config options (`opens`, `links`, `bounces`, `complaints`, `deliveries`) - use fluent API instead: `EmailTracker::enableAllTracking()`
- Unused SES SMTP options (`ping_threshold`, `restart_threshold`, `restart_sleep`)
- Unused `routes.middleware` config option

## [1.1.2] - 2026-01-19

### Removed
- Unused `EMAIL_TRACKER_NOTIFICATION_CHANNEL` config option (notification channel works without it)

## [1.1.1] - 2026-01-19

### Changed
- Documented all environment variables in README

## [1.1.0] - 2026-01-19

### Added
- RFC 8058 one-click unsubscribe support with `List-Unsubscribe` and `List-Unsubscribe-Post` headers
- `UnsubscribeController` for handling unsubscribe requests with signed URL validation
- `EmailUnsubscribeEvent` fired when a user unsubscribes
- `enableUnsubscribeHeaders()` and `disableUnsubscribeHeaders()` methods on TrackingTrait
- Configurable unsubscribe options: mailto fallback, signature expiration, redirect URL
- `provider()` method for explicit provider selection in multi-provider setups

### Fixed
- Custom provider registration now works correctly
- Default provider configuration is properly applied
- Base event handlers added for custom providers

### Changed
- Improved custom provider webhook setup documentation

## [1.0.0] - 2024-01-01

### Added
- Multi-provider support for AWS SES, Resend, Postal, Mailgun, SendGrid, and Postmark
- Configurable table prefix (or no prefix) for database tables
- Provider column in all tables to track which email provider was used
- Dynamic webhook routes (`/webhook/{provider}` pattern)
- Laravel 11, 12, and 13 compatibility
- Modern PHP 8.2+ features (enums, readonly DTOs, match expressions)
- `TracksWithEmail` trait for Mailables
- `EmailTrackerChannel` for notifications
- `EmailValidator` service for bounce/complaint checking
- Migration command from juhasev/laravel-ses (`php artisan email-tracker:migrate-from-ses`)
- Install command (`php artisan email-tracker:install`)
- Legacy route support for backwards compatibility
- `SesMail` facade alias for backwards compatibility

### Changed
- Namespace changed from `Juhasev\LaravelSes` to `R0bdiabl0\EmailTracker`
- Default table names no longer have `laravel_ses_` prefix
- Service provider follows Laravel 11+ best practices
- Uses `publishesMigrations()` for automatic timestamp updates

### Migration from juhasev/laravel-ses
- See [UPGRADE.md](UPGRADE.md) for detailed migration instructions
- Use `php artisan email-tracker:migrate-from-ses` for automatic migration
