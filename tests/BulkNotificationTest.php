<?php

namespace Codeama\BulkNotifications\Tests;

use ArrayObject;
use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\Channels\DatabaseBulkChannel;
use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Jobs\SendBulkNotification;
use Codeama\BulkNotifications\Recipient;
use Codeama\BulkNotifications\Tests\Fixtures\FailingBulkChannel;
use Codeama\BulkNotifications\Tests\Fixtures\GreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\QueuedGreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\RecordingBulkChannel;
use Codeama\BulkNotifications\Tests\Fixtures\Team;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use RuntimeException;

class BulkNotificationTest extends TestCase
{
    public function test_send_now_stores_database_notifications_in_each_recipients_locale(): void
    {
        $users = collect(['de', 'en', 'it'])->map(fn (string $locale): User => $this->createUser($locale));

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification(['database']), chunkSize: 2);

        $this->assertSame(3, DatabaseNotification::query()->count());

        foreach ($users as $user) {
            $stored = $user->notifications()->sole();

            $this->assertSame(GreetingNotification::class, $stored->type);
            $this->assertSame(['locale' => $user->locale, 'name' => $user->name], $stored->data);
            $this->assertNull($stored->read_at);
        }
    }

    public function test_send_now_sends_one_fcm_message_per_notifiable_and_device_and_reports_failures(): void
    {
        Event::fake([NotificationFailed::class]);

        $german = $this->createUser('de', 'token-shared');
        $italian = $this->createUser('it', 'token-shared');
        $english = $this->createUser('en', 'token-dead');
        $this->createUser('en');

        /** @var list<FcmMessage> $sent */
        $sent = [];
        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('sendAll')->once()->andReturnUsing(function (array $messages) use (&$sent): MulticastSendReport {
            $sent = $messages;

            return MulticastSendReport::withItems(array_map(
                fn (FcmMessage $message): SendReport => $message->token === 'token-dead'
                    ? SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, $message->token), new NotFound)
                    : SendReport::success(MessageTarget::with(MessageTarget::TOKEN, $message->token), []),
                $messages,
            ));
        });
        $this->app->instance(Messaging::class, $messaging);

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification([FcmChannel::class]));

        // Like FcmChannel, a device shared by several notifiables gets every one of their messages.
        $this->assertSame(['token-shared', 'token-shared', 'token-dead'], array_map(fn (FcmMessage $message) => $message->token, $sent));
        $this->assertSame(['de', 'it', 'en'], array_map(fn (FcmMessage $message) => $message->notification->body, $sent));

        Event::assertDispatchedTimes(NotificationFailed::class);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $event): bool => $event->notifiable->is($english)
            && $event->channel === FcmChannel::class
            && $event->data['report']->messageWasSentToUnknownToken());
        $this->assertNotNull($german->fresh());
        $this->assertNotNull($italian->fresh());
    }

    public function test_channels_without_a_bulk_implementation_fall_back_to_regular_delivery(): void
    {
        $delivered = $this->recordingChannel();
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification, channels: ['database', 'custom']);

        $this->assertSame([$first->id, $second->id], array_keys($delivered->getArrayCopy()));
        $this->assertSame(2, DatabaseNotification::query()->count());
    }

    public function test_extend_registers_a_bulk_channel_for_the_whole_application(): void
    {
        $received = new ArrayObject;
        $this->app->instance('received', $received);

        app(BulkNotification::class)->extend('custom', RecordingBulkChannel::class);

        $this->createUser('de');
        $this->createUser('it');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification(['custom']), chunkSize: 1);

        $this->assertSame([1, 1], $received->getArrayCopy());
    }

    public function test_send_queues_one_job_per_chunk_of_matching_ids(): void
    {
        Queue::fake();

        $first = $this->createUser('de');
        $second = $this->createUser('it');
        $third = $this->createUser('en');

        app(BulkNotification::class)->send(
            User::query()->whereKey([$first->id, $second->id, $third->id]),
            (new QueuedGreetingNotification)->onConnection('database')->onQueue('notifications'),
            chunkSize: 2,
        );

        Queue::assertPushed(SendBulkNotification::class, 2);
        Queue::assertPushedOn('notifications', SendBulkNotification::class);
        Queue::assertPushed(SendBulkNotification::class, fn (SendBulkNotification $job): bool => $job->model === User::class
            && $job->ids === [$first->id, $second->id]
            && $job->connection === 'database');
        Queue::assertPushed(SendBulkNotification::class, fn (SendBulkNotification $job): bool => $job->ids === [$third->id]);
    }

    public function test_send_queues_already_loaded_models_without_duplicates(): void
    {
        Queue::fake();

        $users = collect(['de', 'it', 'en'])->map(fn (string $locale): User => $this->createUser($locale));

        app(BulkNotification::class)->send(
            $users->push($users->first()),
            (new QueuedGreetingNotification)->afterCommit(),
            chunkSize: 2,
        );

        Queue::assertPushed(SendBulkNotification::class, 2);
        Queue::assertPushed(SendBulkNotification::class, fn (SendBulkNotification $job): bool => $job->afterCommit
            && $job->ids === [$users[0]->id, $users[1]->id]);
        Queue::assertPushed(SendBulkNotification::class, fn (SendBulkNotification $job): bool => $job->ids === [$users[2]->id]);
    }

    public function test_send_rejects_notifiables_that_are_not_models_when_queuing(): void
    {
        Queue::fake();

        try {
            app(BulkNotification::class)->send([$this->createUser('de'), new AnonymousNotifiable], new QueuedGreetingNotification);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(AnonymousNotifiable::class, $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_the_chunk_size_must_be_at_least_one(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The chunk size must be at least 1, [0] given.');

        app(BulkNotification::class)->send(User::query(), new GreetingNotification, chunkSize: 0);
    }

    public function test_send_delivers_notifications_that_are_not_queued_right_away(): void
    {
        Queue::fake();

        $user = $this->createUser('it');

        app(BulkNotification::class)->send(User::query(), new GreetingNotification(['database']));

        Queue::assertNothingPushed();
        $this->assertSame(['locale' => 'it', 'name' => $user->name], $user->notifications()->sole()->getAttribute('data'));
    }

    public function test_queued_chunks_deliver_the_notification(): void
    {
        $users = collect(['de', 'it', 'en'])->map(fn (string $locale): User => $this->createUser($locale));

        // The test queue connection is sync, so the chunk jobs run right away.
        app(BulkNotification::class)->send(User::query(), new QueuedGreetingNotification(['database']), chunkSize: 2);

        $users->each(fn (User $user) => $this->assertSame($user->locale, $user->notifications()->sole()->getAttribute('data')['locale']));
    }

    public function test_a_faked_notification_facade_receives_every_notifiable(): void
    {
        Notification::fake();

        $first = $this->createUser('de');
        $second = $this->createUser('it');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification(['database']));

        Notification::assertSentTo($first, GreetingNotification::class);
        Notification::assertSentTo($second, GreetingNotification::class);
        $this->assertSame(0, DatabaseNotification::query()->count());
    }

    public function test_the_notification_locale_wins_over_the_notifiable_preference(): void
    {
        $user = $this->createUser('de');

        app(BulkNotification::class)->sendNow(User::query(), (new GreetingNotification(['database']))->locale('it'));

        $this->assertSame('it', $user->notifications()->sole()->getAttribute('data')['locale']);
    }

    public function test_every_notifiable_gets_one_id_for_all_its_channels(): void
    {
        $delivered = $this->recordingChannel();
        $users = collect(['de', 'it', 'en'])->map(fn (string $locale): User => $this->createUser($locale));
        $notification = new GreetingNotification;

        app(BulkNotification::class)->sendNow(User::query(), $notification, channels: ['database', 'custom']);

        $storedIds = DatabaseNotification::query()->pluck('id', 'notifiable_id')->all();

        foreach ($users as $user) {
            $this->assertSame($storedIds[$user->id], $delivered[$user->id]->id);
        }

        $this->assertCount(3, array_unique($storedIds));
        $this->assertNull($notification->id, 'The given notification must not be changed.');
    }

    public function test_the_database_channel_rejects_a_notification_without_an_id(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has no id');

        app(DatabaseBulkChannel::class)->send(collect([new Recipient($this->createUser('de'), new GreetingNotification)]));
    }

    public function test_ordered_queries_reach_every_notifiable(): void
    {
        foreach (['c', 'a', 'e', 'b', 'd'] as $name) {
            User::query()->create(['name' => $name]);
        }

        app(BulkNotification::class)->sendNow(User::query()->orderBy('name'), new GreetingNotification(['database']), chunkSize: 2);

        $this->assertSame(5, DatabaseNotification::query()->count());
    }

    public function test_ordered_queries_queue_every_notifiable(): void
    {
        Queue::fake();

        foreach (['c', 'a', 'e', 'b', 'd'] as $name) {
            User::query()->create(['name' => $name]);
        }

        app(BulkNotification::class)->send(User::query()->orderByDesc('name'), new QueuedGreetingNotification, chunkSize: 2);

        $queued = Queue::pushed(SendBulkNotification::class)->flatMap(fn (SendBulkNotification $job): array => $job->ids);
        $this->assertSame(User::query()->pluck('id')->all(), $queued->sort()->values()->all());
    }

    public function test_relations_can_be_sent_to_and_queued(): void
    {
        $members = new EloquentCollection([$this->createUser('de'), $this->createUser('it')]);
        $this->createUser('en');
        $team = Team::query()->create();
        $team->users()->attach($members->modelKeys());

        app(BulkNotification::class)->sendNow($team->users(), new GreetingNotification(['database']), chunkSize: 1);

        $this->assertEqualsCanonicalizing($members->modelKeys(), DatabaseNotification::query()->pluck('notifiable_id')->all());

        Queue::fake();

        app(BulkNotification::class)->send($team->users(), new QueuedGreetingNotification, chunkSize: 1);

        $queued = Queue::pushed(SendBulkNotification::class)->flatMap(fn (SendBulkNotification $job): array => $job->ids);
        $this->assertEqualsCanonicalizing($members->modelKeys(), $queued->all());
    }

    public function test_anonymous_notifiables_skip_the_database_channel(): void
    {
        $delivered = $this->recordingChannel();

        app(BulkNotification::class)->sendNow(
            [(new AnonymousNotifiable)->route('custom', 'someone')],
            new GreetingNotification,
            channels: ['database', 'custom'],
        );

        $this->assertCount(1, $delivered);
        $this->assertSame(0, DatabaseNotification::query()->count());
    }

    public function test_should_send_is_evaluated_once_per_notifiable_and_channel(): void
    {
        Event::fake([NotificationSkipped::class]);
        $delivered = $this->recordingChannel();
        $calls = new ArrayObject;
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        $notification = new class($calls) extends GreetingNotification
        {
            public function __construct(private readonly ArrayObject $calls)
            {
                parent::__construct(['database', 'custom']);
            }

            public function shouldSend(object $notifiable, string $channel): bool
            {
                $this->calls->append("{$notifiable->getKey()}:$channel");

                return $channel !== 'database';
            }
        };

        app(BulkNotification::class)->sendNow(User::query(), $notification);

        $this->assertEqualsCanonicalizing(
            ["$first->id:database", "$second->id:database", "$first->id:custom", "$second->id:custom"],
            $calls->getArrayCopy(),
        );
        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(2, $delivered);

        // NotificationSkipped was added in Laravel 13.28; older senders skip without an event.
        if (class_exists(NotificationSkipped::class)) {
            Event::assertDispatchedTimes(NotificationSkipped::class, 2);
            Event::assertDispatched(NotificationSkipped::class, fn (NotificationSkipped $event): bool => $event->channel === 'database');
        }
    }

    public function test_the_database_channel_responds_with_the_created_notifications(): void
    {
        $calls = new ArrayObject;
        $sent = $this->recordEvents(NotificationSent::class);
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        app(BulkNotification::class)->sendNow(User::query(), $this->afterSendingNotification($calls, ['database']));

        $this->assertSame([$first->id, $second->id], array_column($calls->getArrayCopy(), 0));

        foreach ($calls as $index => [$key, $channel, $response]) {
            $this->assertSame('database', $channel);
            $this->assertInstanceOf(DatabaseNotification::class, $response);
            $this->assertTrue($response->exists);
            $this->assertTrue($response->wasRecentlyCreated);
            $this->assertEquals(DatabaseNotification::query()->findOrFail($response->id)->toArray(), $response->toArray());
            $this->assertSame($key, $response->getAttribute('notifiable_id'));

            // NotificationSent carries the same response, after afterSending() like in Laravel.
            $this->assertSame($response, $sent[$index]->response);
            $this->assertSame('database', $sent[$index]->channel);
        }

        $this->assertCount(2, $sent);
    }

    public function test_custom_bulk_channels_pass_their_responses_on(): void
    {
        $this->app->instance('received', new ArrayObject);
        app(BulkNotification::class)->extend('custom', RecordingBulkChannel::class);
        $calls = new ArrayObject;
        $sent = $this->recordEvents(NotificationSent::class);
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        app(BulkNotification::class)->sendNow(User::query(), $this->afterSendingNotification($calls, ['custom']));

        $this->assertSame([
            [$first->id, 'custom', "sent to $first->id"],
            [$second->id, 'custom', "sent to $second->id"],
        ], $calls->getArrayCopy());
        $this->assertSame(["sent to $first->id", "sent to $second->id"], array_map(
            fn (NotificationSent $event): mixed => $event->response,
            $sent->getArrayCopy(),
        ));
    }

    public function test_a_notification_sending_listener_can_cancel_bulk_delivery(): void
    {
        $skipped = $this->recordEvents(NotificationSkipped::class);
        $first = $this->createUser('de');
        $second = $this->createUser('it');
        Event::listen(NotificationSending::class, fn (NotificationSending $event): ?bool => $event->notifiable->is($first) ? false : null);

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification(['database']));

        $this->assertSame([$second->id], DatabaseNotification::query()->pluck('notifiable_id')->all());

        // NotificationSkipped was added in Laravel 13.28; older senders skip without an event.
        if (class_exists(NotificationSkipped::class)) {
            $this->assertCount(1, $skipped);
            $this->assertTrue($skipped[0]->notifiable->is($first));
            $this->assertSame('database', $skipped[0]->channel);
        }
    }

    public function test_a_throwing_bulk_channel_reports_every_recipient_as_failed_once(): void
    {
        Event::fake([NotificationSent::class]);
        $failed = new ArrayObject;
        $calls = new ArrayObject;
        Event::listen(NotificationFailed::class, function (NotificationFailed $event) use ($failed): void {
            $failed->append([$event->notifiable->getKey(), $event->channel, array_keys($event->data)]);
        });
        app(BulkNotification::class)->extend('failing', FailingBulkChannel::class);
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        try {
            app(BulkNotification::class)->sendNow(User::query(), $this->afterSendingNotification($calls, ['failing']));
            $this->fail('The exception of the bulk channel was not rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The provider is down.', $exception->getMessage());
        }

        $this->assertSame([
            [$first->id, 'failing', ['reported']],
            [$second->id, 'failing', ['exception']],
        ], $failed->getArrayCopy());
        $this->assertCount(0, $calls);
        Event::assertNotDispatched(NotificationSent::class);
    }

    public function test_bulk_channels_fire_sending_for_the_chunk_then_send_then_sent(): void
    {
        $log = new ArrayObject;
        $channel = new readonly class($log) implements BulkChannel
        {
            /**
             * @param  ArrayObject<int, string>  $log
             */
            public function __construct(private ArrayObject $log) {}

            /**
             * @param  Collection<int, Recipient>  $recipients
             * @return array<int, mixed>
             */
            public function send(Collection $recipients): array
            {
                $this->log->append('send');

                return [];
            }
        };
        $this->app->instance($channel::class, $channel);
        app(BulkNotification::class)->extend('ordered', $channel::class);

        Event::listen(NotificationSending::class, fn (NotificationSending $event) => $log->append("sending:{$event->notifiable->getKey()}"));
        Event::listen(NotificationSent::class, fn (NotificationSent $event) => $log->append("sent:{$event->notifiable->getKey()}"));
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        $notification = new class($log) extends GreetingNotification
        {
            /**
             * @param  ArrayObject<int, string>  $log
             */
            public function __construct(private readonly ArrayObject $log)
            {
                parent::__construct(['ordered']);
            }

            /**
             * @noinspection PhpUnusedParameterInspection Laravel's afterSending() signature.
             */
            public function afterSending(object $notifiable, string $channel, mixed $response): void
            {
                $this->log->append("after:{$notifiable->getKey()}");
            }
        };

        app(BulkNotification::class)->sendNow(User::query(), $notification);

        // Like Laravel's sender per notifiable, afterSending() comes before NotificationSent.
        $this->assertSame([
            "sending:$first->id", "sending:$second->id",
            'send',
            "after:$first->id", "sent:$first->id", "after:$second->id", "sent:$second->id",
        ], $log->getArrayCopy());
    }

    public function test_every_event_fires_once_per_recipient_and_channel_with_bulk_and_fallback_channels(): void
    {
        $this->recordingChannel();
        $fired = new ArrayObject;
        Event::listen(
            [NotificationSending::class, NotificationSent::class, NotificationSkipped::class, NotificationFailed::class],
            fn (NotificationSending|NotificationSent|NotificationSkipped|NotificationFailed $event) => $fired->append(
                class_basename($event).":{$event->notifiable->getKey()}:$event->channel",
            ),
        );
        $first = $this->createUser('de');
        $second = $this->createUser('it');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification(['database', 'custom']));

        $expected = [];

        foreach (['NotificationSending', 'NotificationSent'] as $event) {
            foreach ([$first->id, $second->id] as $key) {
                foreach (['database', 'custom'] as $channel) {
                    $expected["$event:$key:$channel"] = 1;
                }
            }
        }

        $counts = array_count_values($fired->getArrayCopy());
        ksort($counts);
        ksort($expected);

        $this->assertSame($expected, $counts);
    }

    public function test_a_faked_notification_facade_receives_queued_notifications(): void
    {
        Queue::fake();
        Notification::fake();

        $user = $this->createUser('de');

        app(BulkNotification::class)->send(User::query(), new QueuedGreetingNotification);

        Notification::assertSentTo($user, QueuedGreetingNotification::class);
        Queue::assertNothingPushed();
    }

    /**
     * A notification that records [notifiable key, channel, response] for every afterSending() call.
     *
     * @param  ArrayObject<int, array{0: mixed, 1: string, 2: mixed}>  $calls
     * @param  array<int, string>  $channels
     */
    private function afterSendingNotification(ArrayObject $calls, array $channels): GreetingNotification
    {
        return new class($calls, $channels) extends GreetingNotification
        {
            /**
             * @param  ArrayObject<int, array{0: mixed, 1: string, 2: mixed}>  $calls
             * @param  array<int, string>  $channels
             */
            public function __construct(private readonly ArrayObject $calls, array $channels)
            {
                parent::__construct($channels);
            }

            public function afterSending(object $notifiable, string $channel, mixed $response): void
            {
                $this->calls->append([$notifiable->getKey(), $channel, $response]);
            }
        };
    }

    /**
     * Records every dispatched event of the given class, in order, without faking it.
     *
     * @template TEvent of object
     *
     * @param  class-string<TEvent>  $event
     * @return ArrayObject<int, TEvent>
     */
    private function recordEvents(string $event): ArrayObject
    {
        $events = new ArrayObject;

        Event::listen($event, fn (object $dispatched) => $events->append($dispatched));

        return $events;
    }

    /**
     * Registers a regular (non-bulk) channel named `custom` that records the delivered notification by notifiable key,
     * in the order of delivery.
     *
     * @return ArrayObject<int|string, BaseNotification>
     */
    private function recordingChannel(): ArrayObject
    {
        $delivered = new ArrayObject;

        app(ChannelManager::class)->extend('custom', fn () => new readonly class($delivered)
        {
            /**
             * @param  ArrayObject<int|string, BaseNotification>  $delivered
             */
            public function __construct(private ArrayObject $delivered) {}

            public function send(object $notifiable, BaseNotification $notification): void
            {
                $this->delivered->offsetSet($notifiable instanceof AnonymousNotifiable ? 0 : $notifiable->getKey(), $notification);
            }
        });

        return $delivered;
    }
}
