<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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

    /**
     * @return BelongsToMany<Team, $this>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_user', 'user_id');
    }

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
