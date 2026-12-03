<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to the OLD address when HR changes somebody's sign-in email (Jose 2026-12-03). */
class SignInEmailChanged extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(private readonly string $name, private readonly string $newEmail) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your EzBizi sign-in email was changed')
            ->greeting("Hi {$this->name},")
            ->line("Your EzBizi sign-in email was changed to {$this->newEmail}. Sign in with that address from now on.")
            ->line('If you did not expect this, contact your manager or HR.');
    }
}
