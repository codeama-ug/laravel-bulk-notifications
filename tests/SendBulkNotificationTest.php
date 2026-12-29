<?php

namespace Codeama\BulkNotifications\Tests;

use ArrayObject;
use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\Jobs\SendBulkNotification;
use Codeama\BulkNotifications\Tests\Fixtures\FailingBulkChannel;
use Codeama\BulkNotifications\Tests\Fixtures\QueuedGreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\RecordingBulkChannel;
use Codeama\BulkNotifications\Tests\Fixtures\RoutedNotification;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class SendBulkNotificationTest extends TestCase
{
    public function test_a_chunk_runs_once_within_60_seconds_by_default(): void
    {
        $job = new SendBulkNotification(User::class, [1], new QueuedGreetingNotification);

        $this->assertSame(1, $job->tries);
        $this->assertSame(60, $job->timeout);
        $this->assertNull($job->maxExceptions);
        $this->assertFalse($job->failOnTimeout);
        $this->assertFalse($job->shouldBeEncrypted);
        $this->assertNull($job->backoff());
        $this->assertNull($job->retryUntil());
    }

    public function test_the_job_takes_its_settings_from_the_notification(): void
    {
        $retryUntil = Date::now()->addHour();

        $notification = new class($retryUntil) extends QueuedGreetingNotification implements ShouldBeEncrypted, ShouldQueueAfterCommit
        {
            public int $tries = 3;

            public int $timeout = 300;

            public int $maxExceptions = 2;

            public bool $failOnTimeout = true;

            public function __construct(private readonly DateTimeInterface $until)
            {
                parent::__construct();
            }

            /**
             * @return list<int>
             */
            public function backoff(): array
            {
                return [10, 60];
            }

            public function retryUntil(): DateTimeInterface
            {
                return $this->until;
            }
        };

        $job = new SendBulkNotification(User::class, [1], $notification->onConnection('redis')->onQueue('mail')->delay(30));

        $this->assertSame(3, $job->tries);
        $this->assertSame(300, $job->timeout);
        $this->assertSame(2, $job->maxExceptions);
        $this->assertTrue($job->failOnTimeout);
        $this->assertTrue($job->shouldBeEncrypted);
        $this->assertTrue($job->afterCommit);
        $this->assertSame([10, 60], $job->backoff());
        $this->assertSame($retryUntil, $job->retryUntil());
        $this->assertSame('redis', $job->connection);
        $this->assertSame('mail', $job->queue);
        $this->assertSame(30, $job->delay);
    }

    public function test_a_per_channel_delay_is_ignored(): void
    {
        $job = new SendBulkNotification(User::class, [1], (new QueuedGreetingNotification)->delay(['database' => 30]));

        $this->assertNull($job->delay);
    }

    public function test_queue_attributes_of_the_notification_are_read(): void
    {
        if (! class_exists(Tries::class)) {
            $this->markTestSkipped('This Laravel version has no queue attributes.');
        }

        $job = new SendBulkNotification(User::class, [1], new Fixtures\AttributedNotification);

        $this->assertSame(5, $job->tries);
        $this->assertSame(120, $job->timeout);
    }

    public function test_a_chunk_is_loaded_from_the_write_connection(): void
    {
        $received = new ArrayObject;
        $this->app->instance('received', $received);
        app(BulkNotification::class)->extend('custom', RecordingBulkChannel::class);

        // The read connection is a database without any tables, like a replica that has not caught up yet.
        $this->createConnection('replicated', ['read' => ['database' => ':memory:'], 'write' => ['database' => ':memory:']]);
        $user = User::on('replicated')->create(['name' => 'New user']);

        app(BulkNotification::class)->send([$user], new QueuedGreetingNotification(['custom']));

        $this->assertSame([1], $received->getArrayCopy());
    }

    public function test_a_failure_in_a_regular_channel_only_affects_its_recipient(): void
    {
        $this->useDatabaseQueue();
        $users = array_map(fn (): User => $this->createUser('de'), range(1, 4));
        $ids = array_column($users, 'id');
        $delivered = $this->channelFailingOnceFor($users[1]);

        app(BulkNotification::class)->send(User::query(), new QueuedGreetingNotification(['database', 'custom']));
        $this->assertSame(1, DB::table('jobs')->count());

        $this->work();

        $this->assertSame([$ids[0], $ids[2], $ids[3]], array_keys($delivered->getArrayCopy()));
        $this->assertSame(1, DB::table('failed_jobs')->count());

        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();

        $this->assertSame([$ids[0], $ids[2], $ids[3], $ids[1]], array_keys($delivered->getArrayCopy()));
        $this->assertSame([1, 1, 1, 1], array_values(array_map(count(...), $delivered->getArrayCopy())));
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // Everyone has one stored notification, with the id that the other channel got.
        $stored = DatabaseNotification::query()->pluck('id', 'notifiable_id')->all();
        $this->assertSame(4, DatabaseNotification::query()->count());

        foreach ($ids as $id) {
            $this->assertSame([$stored[$id]], $delivered[$id]);
        }
    }

    public function test_regular_channels_use_the_queue_settings_per_notifiable_and_channel(): void
    {
        Queue::fake();
        $users = [$this->createUser('de'), $this->createUser('it')];

        $this->handleChunk(new RoutedNotification(['database', 'custom']));

        Queue::assertPushed(SendQueuedNotifications::class, 2);

        foreach ($users as $user) {
            Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notifiables->sole()->is($user)
                && $job->channels === ['custom']
                && $job->connection === 'redis'
                && $job->queue === 'mail'
                && $job->delay === $user->id * 10
                && $job->middleware === ["custom:$user->id", 'from-property']);
        }
    }

    public function test_regular_channels_stay_on_the_queue_of_the_chunk_and_do_not_wait_again(): void
    {
        Queue::fake();
        $this->createUser('de');

        $this->handleChunk((new QueuedGreetingNotification(['custom']))->onConnection('redis')->onQueue('notifications')->delay(30));
        $this->handleChunk((new QueuedGreetingNotification(['custom']))->delay(['custom' => 60, 'database' => 90]));

        $jobs = Queue::pushed(SendQueuedNotifications::class);
        $this->assertSame(['redis', null], $jobs->pluck('connection')->all());
        $this->assertSame(['notifications', null], $jobs->pluck('queue')->all());
        $this->assertSame([null, 60], $jobs->pluck('delay')->all());
    }

    public function test_regular_channels_are_queued_after_the_bulk_channels_succeeded(): void
    {
        Queue::fake();
        app(BulkNotification::class)->extend('failing', FailingBulkChannel::class);
        $this->createUser('de');

        try {
            $this->handleChunk(new QueuedGreetingNotification(['custom', 'failing']));
            $this->fail('The exception of the bulk channel was not rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The provider is down.', $exception->getMessage());
        }

        // Otherwise a retry of the chunk would deliver them again.
        Queue::assertNothingPushed();
    }

    public function test_a_faked_notification_facade_receives_the_notifications_of_a_chunk(): void
    {
        Queue::fake();
        Notification::fake();
        $user = $this->createUser('de');

        $this->handleChunk(new QueuedGreetingNotification(['database', 'custom']));

        Notification::assertSentTo($user, QueuedGreetingNotification::class);
        Queue::assertNothingPushed();
    }

    public function test_a_failed_job_calls_the_notifications_failed_method(): void
    {
        $failures = new ArrayObject;

        $notification = new class($failures) extends QueuedGreetingNotification
        {
            public function __construct(private readonly ArrayObject $failures)
            {
                parent::__construct();
            }

            public function failed(Throwable $exception): void
            {
                $this->failures->append($exception->getMessage());
            }
        };

        (new SendBulkNotification(User::class, [1], $notification))->failed(new RuntimeException('FCM is down'));

        $this->assertSame(['FCM is down'], $failures->getArrayCopy());
    }

    /**
     * Runs the job for one chunk of all users.
     */
    private function handleChunk(QueuedGreetingNotification $notification): void
    {
        $this->app->call([new SendBulkNotification(User::class, User::query()->pluck('id')->all(), $notification), 'handle']);
    }

    /**
     * Registers a regular channel named `custom` that throws for the given user the first time.
     *
     * @return ArrayObject<int, list<string>> The ids of the notifications that were delivered to every user.
     */
    private function channelFailingOnceFor(User $user): ArrayObject
    {
        $delivered = new ArrayObject;

        app(ChannelManager::class)->extend('custom', fn () => new class($delivered, $user->id)
        {
            /**
             * @param  ArrayObject<int, list<string>>  $delivered
             */
            public function __construct(private readonly ArrayObject $delivered, private ?int $failFor) {}

            public function send(User $notifiable, BaseNotification $notification): void
            {
                if ($notifiable->id === $this->failFor) {
                    $this->failFor = null;

                    throw new RuntimeException('Mailbox not found.');
                }

                $this->delivered[$notifiable->id] = [...$this->delivered[$notifiable->id] ?? [], $notification->id];
            }
        });

        return $delivered;
    }

    private function useDatabaseQueue(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
        ]);

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0]);
    }
}
