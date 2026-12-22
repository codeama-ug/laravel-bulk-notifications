<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

use Codeama\BulkNotifications\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The database of the benchmarks, configured with BENCH_DB_* environment variables (see README.md), with the same
 * users and notifications tables as the test suite (tests/TestCase.php). Expects the app in `$this->app`.
 */
trait UsesBenchDatabase
{
    private function configureDatabase(): void
    {
        $driver = getenv('BENCH_DB_CONNECTION') ?: 'mysql';

        $connection = match ($driver) {
            'sqlite' => [
                'driver' => 'sqlite',
                'database' => getenv('BENCH_DB_DATABASE') ?: ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'mysql', 'mariadb' => [
                'driver' => $driver,
                'host' => getenv('BENCH_DB_HOST') ?: '127.0.0.1',
                'port' => getenv('BENCH_DB_PORT') ?: '3306',
                'database' => getenv('BENCH_DB_DATABASE') ?: 'bulk_notifications_bench',
                'username' => getenv('BENCH_DB_USERNAME') ?: 'root',
                'password' => getenv('BENCH_DB_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
            ],
            default => throw new InvalidArgumentException("Unsupported BENCH_DB_CONNECTION [$driver]."),
        };

        $this->app['config']->set('database.connections.bench', $connection);
        $this->app['config']->set('database.default', 'bench');
    }

    /**
     * Same schema as the test suite (tests/TestCase.php).
     */
    private function createSchema(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('locale')->nullable();
            $table->string('fcm_token')->nullable();
            $table->timestamps();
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
     * @return Collection<int, User>
     */
    private function seedUsers(int $count): Collection
    {
        $now = Date::now();

        foreach (array_chunk(range(1, $count), 1000) as $ids) {
            DB::table('users')->insert(array_map(fn (int $id): array => [
                'name' => "User $id",
                'locale' => $id % 2 === 0 ? 'en' : 'de',
                'created_at' => $now,
                'updated_at' => $now,
            ], $ids));
        }

        return User::query()->orderBy('id')->get();
    }
}
