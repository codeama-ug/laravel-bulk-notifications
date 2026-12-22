<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Recipient;
use Illuminate\Support\Collection;

/**
 * Records the size of every chunk it receives in the container's `received` ArrayObject, and responds with the
 * notifiable's key.
 */
class RecordingBulkChannel implements BulkChannel
{
    /**
     * @param  Collection<int, Recipient>  $recipients
     * @return array<int, string>
     */
    public function send(Collection $recipients): array
    {
        app('received')->append($recipients->count());

        return $recipients->map(fn (Recipient $recipient): string => 'sent to '.$recipient->notifiable->getKey())->all();
    }
}
