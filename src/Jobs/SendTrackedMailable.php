<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Jobs;

use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use R0bdiabl0\EmailTracker\TrackedMailer;

class SendTrackedMailable extends SendQueuedMailable
{
    public function __construct(
        Mailable $mailable,
        private string $provider,
        private array $trackingSettings,
        private ?int $batchId,
    ) {
        parent::__construct($mailable);
    }

    public function handle(MailFactory $factory): void
    {
        app(TrackedMailer::class)->sendQueued($this->mailable, $this->provider, $this->trackingSettings, $this->batchId);
    }
}
