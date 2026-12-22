<?php

namespace Codeama\BulkNotifications\Contracts;

use Codeama\BulkNotifications\Recipient;
use Illuminate\Support\Collection;

/**
 * A notification channel that can deliver one notification to many notifiables at once.
 */
interface BulkChannel
{
    /**
     * Deliver the notification to all given recipients through this one channel.
     *
     * Every recipient carries its own copy of the notification, with the id to use for that notifiable.
     * The recipients may have different locales. Implementations render every recipient on their own,
     * by wrapping each `toX()` call in Laravel's `Localizable::withLocale()` with {@see Recipient::locale()}.
     *
     * Returns what Laravel's regular channel returns from send() for each notifiable, keyed like the recipients.
     * BulkNotification passes each response to the notification's afterSending() and the NotificationSent event,
     * as Laravel does. A missing key means null.
     *
     * @param  Collection<int, Recipient>  $recipients
     * @return array<int, mixed>
     */
    public function send(Collection $recipients): array;
}
