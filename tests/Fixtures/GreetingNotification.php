<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Records the locale that was active while it was rendered, so tests can check the per-notifiable translation.
 */
class GreetingNotification extends Notification
{
    use Queueable;

    /**
     * @param  array<int, string>  $channels
     */
    public function __construct(protected array $channels = ['database', FcmChannel::class]) {}

    /**
     * The same channels for every notifiable, so the notifiable is not needed (Laravel's via() signature).
     *
     * @noinspection PhpUnusedParameterInspection
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['locale' => app()->getLocale(), 'name' => $notifiable->name];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return new FcmMessage(notification: new FcmNotification(title: 'Hello '.$notifiable->name, body: app()->getLocale()));
    }
}
