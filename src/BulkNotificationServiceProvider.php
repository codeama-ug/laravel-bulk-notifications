<?php

namespace Codeama\BulkNotifications;

use Codeama\BulkNotifications\Channels\FcmBulkChannel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use NotificationChannels\Fcm\FcmChannel;

class BulkNotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A singleton, so bulk channels registered with extend() (e.g. in an app service provider) stay registered.
        $this->app->singleton(BulkNotification::class, function (Application $app): BulkNotification {
            $bulkNotification = new BulkNotification($app);

            // laravel-notification-channels/fcm is optional, its bulk channel is only registered when it's installed.
            if (class_exists(FcmChannel::class)) {
                $bulkNotification->extend(FcmChannel::class, FcmBulkChannel::class);
            }

            return $bulkNotification;
        });
    }
}
