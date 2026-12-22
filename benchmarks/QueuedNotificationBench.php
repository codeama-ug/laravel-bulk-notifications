<?php

namespace Codeama\BulkNotifications\Benchmarks;

use Codeama\BulkNotifications\Benchmarks\Support\CountsDatabaseQueries;
use Codeama\BulkNotifications\Benchmarks\Support\CountsQueries;
use Codeama\BulkNotifications\Benchmarks\Support\UsesBenchDatabase;
use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\BulkNotificationServiceProvider;
use Codeama\BulkNotifications\Tests\Fixtures\QueuedGreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application as Testbench;
use PhpBench\Attributes as Bench;

/**
 * Compares queueing a notification with Laravel's Notification::send() (one job per notifiable and channel) with
 * BulkNotification::send() (one job per chunk of 500 notifiables), on Laravel's database queue driver.
 *
 * Only the queueing is measured, not running the jobs. The notification is sent through one channel (database),
 * so Laravel queues one job per notifiable; with more channels it queues one per channel on top.
 * With the database queue driver every queued job is one INSERT, so the `queries` column also shows the number of
 * jobs (see {@see CountsQueries}). BulkNotification::send() is measured twice: with the loaded models, like
 * Laravel, and with a query, of which only the primary keys are read.
 *
 * Setting up the app, the schema and the notifiables happens in setUp(), outside the timed region. Every iteration
 * runs in its own process and starts with an empty jobs table.
 *
 * The database is configured with BENCH_DB_* environment variables, see README.md.
 */
#[Bench\Executor('query_count')]
#[Bench\BeforeMethods('setUp')]
#[Bench\ParamProviders('provideNotifiableCounts')]
#[Bench\Revs(1)]
#[Bench\Iterations(5)]
#[Bench\OutputTimeUnit('milliseconds', precision: 1)]
class QueuedNotificationBench implements CountsQueries
{
    use CountsDatabaseQueries;
    use UsesBenchDatabase;

    private Application $app;

    /** @var Collection<int, User> */
    private Collection $users;

    private QueuedGreetingNotification $notification;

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
        $this->app['config']->set('queue.default', 'database');
        $this->app['config']->set('queue.connections.database', [
            'driver' => 'database',
            'connection' => 'bench',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ]);
        $this->app->register(BulkNotificationServiceProvider::class);

        $this->createSchema();
        $this->createJobsTable();
        $this->users = $this->seedUsers($params['notifiables']);
        $this->notification = new QueuedGreetingNotification(['database']);

        $this->countDatabaseQueries();
    }

    #[Bench\Subject]
    public function benchLaravelSend(): void
    {
        Notification::send($this->users, $this->notification);
    }

    #[Bench\Subject]
    public function benchBulkSend(): void
    {
        $this->app->make(BulkNotification::class)->send($this->users, $this->notification);
    }

    #[Bench\Subject]
    public function benchBulkSendQuery(): void
    {
        $this->app->make(BulkNotification::class)->send(User::query(), $this->notification);
    }

    /**
     * Same table as Laravel's jobs migration.
     */
    private function createJobsTable(): void
    {
        Schema::dropIfExists('jobs');

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
}
