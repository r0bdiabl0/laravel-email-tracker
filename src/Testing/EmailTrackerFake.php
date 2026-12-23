<?php

declare(strict_types=1);

namespace R0bdiabl0\EmailTracker\Testing;

use Closure;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert;
use R0bdiabl0\EmailTracker\TrackedMailer;
use Symfony\Component\Mailer\Transport\NullTransport;

class EmailTrackerFake extends TrackedMailer
{
    private Collection $sends;

    public function __construct()
    {
        parent::__construct('email-tracker', app('view'), new NullTransport);

        $this->sends = new Collection;
        $this->setProvider(config('email-tracker.default_provider', 'ses'));
    }

    protected function switchTransportForProvider(string $provider): void {}

    public function send($view, array $data = [], $callback = null): ?SentMessage
    {
        $this->sends->push($view instanceof Mailable ? clone $view : $view);

        return null;
    }

    protected function dispatchTrackedMailable(Mailable $mailable, $queue, $delay)
    {
        return $this->send($mailable);
    }

    public function assertSent(Closure $callback): void
    {
        Assert::assertTrue($this->sends->contains(fn ($message) => $callback($message)), 'No matching tracked email was sent.');
    }

    public function assertNotSent(Closure $callback): void
    {
        Assert::assertFalse($this->sends->contains(fn ($message) => $callback($message)), 'A matching tracked email was sent.');
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->sends);
    }
}
