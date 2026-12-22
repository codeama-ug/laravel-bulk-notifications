<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Recipient;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Reports a failure for the first recipient itself, like the FCM channel does, then throws for the whole chunk.
 */
class FailingBulkChannel implements BulkChannel
{
    /**
     * @param  Collection<int, Recipient>  $recipients
     */
    public function send(Collection $recipients): array
    {
        $first = $recipients->firstOrFail();

        event(new NotificationFailed($first->notifiable, $first->notification, 'failing', ['reported' => 'by the channel']));

        throw new RuntimeException('The provider is down.');
    }
}
