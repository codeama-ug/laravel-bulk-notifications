<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Notifications\DatabaseNotification;

/**
 * A custom notification model that stores its data encrypted. Without timestamps, so its rows have other columns than
 * those of Laravel's model in the same table.
 */
class EncryptedDatabaseNotification extends DatabaseNotification
{
    public $timestamps = false;

    protected $casts = [
        'data' => 'encrypted:array',
        'read_at' => 'datetime',
    ];
}
