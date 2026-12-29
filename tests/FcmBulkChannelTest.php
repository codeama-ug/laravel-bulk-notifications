<?php

namespace Codeama\BulkNotifications\Tests;

use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\Tests\Fixtures\GreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\RoutesNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\RegistrationToken;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use TypeError;

class FcmBulkChannelTest extends TestCase
{
    /**
     * @var list<list<FcmMessage>> the messages of every sendAll() call
     */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([NotificationFailed::class]);

        $messaging = Mockery::mock(Messaging::class);
        $messaging->shouldReceive('sendAll')->andReturnUsing(function (array $messages): MulticastSendReport {
            $this->requests[] = $messages;

            return MulticastSendReport::withItems(array_map(
                fn (FcmMessage $message): SendReport => str_starts_with($message->token, 'dead')
                    ? SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, $message->token), new NotFound)
                    : SendReport::success(MessageTarget::with(MessageTarget::TOKEN, $message->token), []),
                $messages,
            ));
        });
        $this->app->instance(Messaging::class, $messaging);
    }

    public function test_messages_are_sent_in_batches_of_500(): void
    {
        User::query()->insert(array_map(
            fn (int $number): array => ['name' => "User $number", 'locale' => 'en', 'fcm_token' => "token-$number"],
            range(1, 501),
        ));

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification([FcmChannel::class]), chunkSize: 1000);

        $this->assertSame([500, 1], array_map('count', $this->requests));
        Event::assertNotDispatched(NotificationFailed::class);
    }

    public function test_every_device_of_a_notifiable_gets_the_message(): void
    {
        $user = $this->createUser('it', 'token-phone,dead-tablet');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification([FcmChannel::class]));

        $this->assertCount(1, $this->requests);
        $this->assertSame(['token-phone', 'dead-tablet'], array_map(fn (FcmMessage $message) => $message->token, $this->requests[0]));
        $this->assertSame(['it', 'it'], array_map(fn (FcmMessage $message) => $message->notification->body, $this->requests[0]));

        Event::assertDispatchedTimes(NotificationFailed::class);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $event): bool => $event->notifiable->is($user)
            && $event->data['report']->target()->value() === 'dead-tablet');
    }

    public function test_token_objects_are_accepted_and_empty_tokens_left_out(): void
    {
        $notifiable = $this->notifiableWithRoute([RegistrationToken::fromValue('token-object'), '', null, 'token-string']);

        app(BulkNotification::class)->sendNow([$notifiable], new GreetingNotification([FcmChannel::class]));

        $this->assertSame(['token-object', 'token-string'], array_map(fn (FcmMessage $message) => $message->token, $this->requests[0]));
    }

    public function test_a_route_of_another_type_fails_like_in_fcm_channel(): void
    {
        $notifiable = $this->notifiableWithRoute(collect(['token']));

        $this->expectException(TypeError::class);

        app(BulkNotification::class)->sendNow([$notifiable], new GreetingNotification([FcmChannel::class]));
    }

    public function test_failed_messages_are_reported_in_the_notifiables_locale(): void
    {
        $fake = Event::getFacadeRoot();
        Event::swap($fake->dispatcher);
        $locales = [];
        Event::listen(NotificationFailed::class, function () use (&$locales): void {
            $locales[] = app()->getLocale();
        });
        $this->createUser('de', 'dead-phone');
        $this->createUser('it', 'dead-tablet');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification([FcmChannel::class]));

        $this->assertSame(['de', 'it'], $locales);
    }

    public function test_a_shared_token_reports_to_every_notifiable_that_uses_it(): void
    {
        Event::fake([NotificationFailed::class, NotificationSent::class]);
        $first = $this->createUser('de', 'dead-shared');
        $second = $this->createUser('it', 'dead-shared,token-own');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification([FcmChannel::class]));

        $this->assertSame(['dead-shared', 'dead-shared', 'token-own'], array_map(fn (FcmMessage $message) => $message->token, $this->requests[0]));

        // Each send report goes to the notifiable whose message it was, even though the token is the same.
        Event::assertDispatchedTimes(NotificationFailed::class, 2);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $event): bool => $event->notifiable->is($first));
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $event): bool => $event->notifiable->is($second));
        Event::assertDispatched(NotificationSent::class, fn (NotificationSent $event): bool => $event->notifiable->is($first)
            && $event->response->first()->count() === 1);
        Event::assertDispatched(NotificationSent::class, fn (NotificationSent $event): bool => $event->notifiable->is($second)
            && $event->response->first()->count() === 2
            && $event->response->first()->successes()->count() === 1);
    }

    public function test_every_recipient_gets_its_send_reports_as_response(): void
    {
        Event::fake([NotificationFailed::class, NotificationSent::class]);
        $user = $this->createUser('it', 'token-phone,dead-tablet');
        $withoutDevice = $this->createUser('en');

        app(BulkNotification::class)->sendNow(User::query(), new GreetingNotification([FcmChannel::class]));

        // Like FcmChannel: a collection of MulticastSendReports, or null for a notifiable without tokens.
        Event::assertDispatched(NotificationSent::class, fn (NotificationSent $event): bool => $event->notifiable->is($user)
            && $event->response instanceof Collection
            && $event->response->first() instanceof MulticastSendReport
            && $event->response->first()->successes()->count() === 1
            && $event->response->first()->failures()->count() === 1);
        Event::assertDispatched(NotificationSent::class, fn (NotificationSent $event): bool => $event->notifiable->is($withoutDevice)
            && $event->response === null);
    }

    /**
     * A notifiable whose routeNotificationForFcm() returns the given value.
     */
    private function notifiableWithRoute(mixed $route): object
    {
        return new class($route)
        {
            use RoutesNotifications;

            public string $name = 'User';

            public function __construct(private readonly mixed $route) {}

            public function routeNotificationForFcm(): mixed
            {
                return $this->route;
            }
        };
    }
}
