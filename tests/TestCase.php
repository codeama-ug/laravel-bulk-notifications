<?php

namespace Codeama\BulkNotifications\Tests;

use Codeama\BulkNotifications\BulkNotificationServiceProvider;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [BulkNotificationServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'sync');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->createUsersTable();

        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        Schema::create('team_user', function (Blueprint $table): void {
            $table->foreignId('team_id');
            $table->foreignId('user_id');
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Adds a connection to an in-memory database of its own, with only a users table.
     *
     * @param  array<string, mixed>  $config
     */
    protected function createConnection(string $name, array $config = []): void
    {
        config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', ...$config]]);

        $this->createUsersTable($name);
    }

    private function createUsersTable(?string $connection = null): void
    {
        Schema::connection($connection)->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('locale')->nullable();
            $table->string('fcm_token')->nullable();
            $table->timestamps();
        });
    }

    protected function createUser(string $locale, ?string $fcmToken = null): User
    {
        static $number = 0;

        return User::query()->create(['name' => 'User '.++$number, 'locale' => $locale, 'fcm_token' => $fcmToken]);
    }
}
