<?php

namespace Codeama\BulkNotifications\Benchmarks;

use Codeama\BulkNotifications\Benchmarks\Support\CountsDatabaseQueries;
use Codeama\BulkNotifications\Benchmarks\Support\CountsQueries;
use Codeama\BulkNotifications\Benchmarks\Support\UsesBenchDatabase;
use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\BulkNotificationServiceProvider;
use Codeama\BulkNotifications\Tests\Fixtures\GreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Notification;
use Orchestra\Testbench\Foundation\Application as Testbench;
use PhpBench\Attributes as Bench;

/**
 * Compares Laravel's Notification::sendNow() (one INSERT per notifiable) with BulkNotification::sendNow()
 * (multi-row INSERTs) on the database channel.
 *
 * Setting up the app, the schema and the notifiables happens in setUp(), outside the timed region, so only the
 * sending is measured. Every iteration runs in its own process and starts with an empty notifications table.
 *
 * The queries of the sending are counted as well (the `queries` column, see {@see CountsQueries}).
 *
 * The database is configured with BENCH_DB_* environment variables, see README.md.
 */
#[Bench\Executor('query_count')]
#[Bench\BeforeMethods('setUp')]
#[Bench\ParamProviders('provideNotifiableCounts')]
#[Bench\Revs(1)]
#[Bench\Iterations(5)]
#[Bench\OutputTimeUnit('milliseconds', precision: 1)]
class DatabaseChannelBench implements CountsQueries
{
    use CountsDatabaseQueries;
    use UsesBenchDatabase;

    private Application $app;

    /** @var Collection<int, User> */
    private Collection $users;

    private GreetingNotification $notification;

    /**
     * @return Generator<string, array{notifiables: int}>
     */
    public function provideNotifiableCounts(): Generator
    {
        yield '100' => ['notifiables' => 100];
        yield '1000' => ['notifiables' => 1000];
        yield '5000' => ['notifiables' => 5000];
    }

    /**
     * @param  array{notifiables: int}  $params
     */
    public function setUp(array $params): void
    {
        $this->app = Testbench::create();
        $this->configureDatabase();
        $this->app->register(BulkNotificationServiceProvider::class);

        $this->createSchema();
        $this->users = $this->seedUsers($params['notifiables']);
        $this->notification = new GreetingNotification(['database']);

        $this->countDatabaseQueries();
    }

    #[Bench\Subject]
    public function benchLaravelSendNow(): void
    {
        Notification::sendNow($this->users, $this->notification);
    }

    #[Bench\Subject]
    public function benchBulkSendNow(): void
    {
        $this->app->make(BulkNotification::class)->sendNow($this->users, $this->notification);
    }
}
