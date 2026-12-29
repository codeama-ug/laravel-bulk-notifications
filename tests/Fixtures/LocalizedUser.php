<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;

/**
 * Has a global scope: only users with a locale are found, unless a query drops the scope.
 */
class LocalizedUser extends User
{
    protected $table = 'users';

    protected static function booted(): void
    {
        static::addGlobalScope('localized', fn (Builder $query) => $query->whereNotNull('locale'));
    }
}
