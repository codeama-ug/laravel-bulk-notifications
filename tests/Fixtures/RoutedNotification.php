<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

/**
 * Uses the queue settings that Laravel evaluates per notifiable and channel.
 */
class RoutedNotification extends QueuedGreetingNotification
{
    public $middleware = ['from-property'];

    /**
     * @return array<string, string>
     */
    public function viaConnections(): array
    {
        return ['custom' => 'redis'];
    }

    /**
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        return ['custom' => 'mail'];
    }

    /**
     * @return array<string, int>
     */
    public function withDelay(object $notifiable): array
    {
        return ['custom' => $notifiable->getKey() * 10];
    }

    /**
     * @return list<string>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return ["$channel:{$notifiable->getKey()}"];
    }
}
