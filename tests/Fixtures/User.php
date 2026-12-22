<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

/**
 * @property int $id
 * @property string $name
 * @property string|null $locale
 * @property string|null $fcm_token Device tokens, comma-separated.
 */
class User extends Model implements HasLocalePreference
{
    use Notifiable;

    protected $guarded = [];

    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * Several device tokens are stored comma-separated.
     *
     * @return list<string>
     */
    public function routeNotificationForFcm(): array
    {
        return $this->fcm_token === null ? [] : explode(',', $this->fcm_token);
    }
}
