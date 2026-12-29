<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\MorphMany;

class UserWithEncryptedNotifications extends User
{
    protected $table = 'users';

    /**
     * @return MorphMany<EncryptedDatabaseNotification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(EncryptedDatabaseNotification::class, 'notifiable');
    }
}
