<?php

namespace App\Domain\Commerce\Notifications;

use App\Domain\Learning\Models\Course;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "You're enrolled — start your course." Sent once, from
 * OrderFulfillmentService, so it goes out however the payment was confirmed
 * (the buyer's browser returning, the webhook, or the scheduled check) —
 * including when they closed the browser straight after paying. Queued, so a
 * slow or failing mail server never delays or breaks fulfilment.
 */
class CoursePurchasedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private Course $course,
        private int $totalCents,
        private string $currency,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // /start/{slug} sends a logged-in learner to the course page and
        // anyone else through login first, then on to the same place.
        $startUrl = rtrim((string) config('services.frontend.url'), '/')."/start/{$this->course->slug}";

        $amount = ($this->currency === 'NGN' ? '₦' : $this->currency.' ').number_format($this->totalCents / 100, 2);

        return (new MailMessage)
            ->subject("You're enrolled: {$this->course->title}")
            ->greeting("Hello {$notifiable->name},")
            ->line("We've received your payment of **{$amount}** and you now have access to **{$this->course->title}**.")
            ->action('Start your course', $startUrl)
            ->line('You can come back to it at any time: sign in with this email address and open "My Courses".');
    }
}
