<?php

namespace Codeama\BulkNotifications;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Notifications\Notification;

/**
 * One notifiable of a bulk delivery, with its own copy of the notification.
 *
 * As in Laravel's NotificationSender, every notifiable gets a copy of the notification whose `id` is shared by all
 * channels of that notifiable, so e.g. a broadcast carries the id of the stored database notification.
 */
final readonly class Recipient
{
    public function __construct(
        public object $notifiable,
        public Notification $notification,
    ) {}

    /**
     * The locale to activate while rendering the notification for this notifiable. Same resolution as Laravel's
     * NotificationSender: the notification's locale wins over the notifiable's preference.
     */
    public function locale(): ?string
    {
        return $this->notification->locale
            ?? ($this->notifiable instanceof HasLocalePreference ? $this->notifiable->preferredLocale() : null);
    }
}
