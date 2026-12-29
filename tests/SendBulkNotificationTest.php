<?php

namespace Codeama\BulkNotifications\Tests;

use ArrayObject;
use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\Jobs\SendBulkNotification;
use Codeama\BulkNotifications\Tests\Fixtures\QueuedGreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\RecordingBulkChannel;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Date;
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
}
