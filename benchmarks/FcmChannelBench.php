<?php

namespace Codeama\BulkNotifications\Benchmarks;

use Codeama\BulkNotifications\Benchmarks\Support\CountsDatabaseQueries;
use Codeama\BulkNotifications\Benchmarks\Support\CountsQueries;
use Codeama\BulkNotifications\Benchmarks\Support\FakeFcmServer;
use Codeama\BulkNotifications\BulkNotification;
use Codeama\BulkNotifications\BulkNotificationServiceProvider;
use Codeama\BulkNotifications\Tests\Fixtures\GreetingNotification;
use Codeama\BulkNotifications\Tests\Fixtures\User;
use Generator;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use NotificationChannels\Fcm\FcmChannel;
use Orchestra\Testbench\Foundation\Application as Testbench;
use PhpBench\Attributes as Bench;

/**
 * Compares Laravel's Notification::sendNow() through the FcmChannel (one sendMulticast() per notifiable, so one
 * request after the other) with BulkNotification::sendNow() (sendAll() per 500 messages, sent concurrently).
 *
 * Firebase is replaced by a local server that answers after BENCH_FCM_LATENCY_MS (default 50 ms), see
 * {@see FakeFcmServer}. The real SDK, Guzzle and curl are used, so the results mainly show how the two channels
 * deal with network latency. The numbers scale with the latency, so set it to what you see against FCM.
 *
 * Every notifiable has one device token. No database is needed: the notifiables are not loaded from one, and the
 * `queries` column confirms that sending runs no queries either.
 */
#[Bench\Executor('query_count')]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
#[Bench\ParamProviders('provideNotifiableCounts')]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
#[Bench\OutputTimeUnit('milliseconds', precision: 1)]
class FcmChannelBench implements CountsQueries
{
    use CountsDatabaseQueries;

    private Application $app;

    private FakeFcmServer $server;

    /** @var Collection<int, User> */
    private Collection $users;

    private GreetingNotification $notification;

    /**
     * Fewer notifiables than the database benchmark: at 50 ms per request, Laravel's channel needs 50 s for 1,000.
     *
     * @return Generator<string, array{notifiables: int}>
     */
    public function provideNotifiableCounts(): Generator
    {
        yield '100' => ['notifiables' => 100];
        yield '1000' => ['notifiables' => 1000];
    }

    /**
     * @param  array{notifiables: int}  $params
     */
    public function setUp(array $params): void
    {
        $this->app = Testbench::create();
        $this->app->register(BulkNotificationServiceProvider::class);

        $this->server = new FakeFcmServer((int) (getenv('BENCH_FCM_LATENCY_MS') ?: 50));
        $messaging = $this->server->messaging();
        $this->app->instance(Messaging::class, $messaging);

        // fetch the OAuth token and open a connection before the timer starts
        $messaging->send(CloudMessage::new()->withToken('warmup'));

        $this->users = Collection::times($params['notifiables'], fn (int $id): User => new User([
            'name' => "User $id",
            'locale' => $id % 2 === 0 ? 'en' : 'de',
            'fcm_token' => "token-$id",
        ]));
        $this->notification = new GreetingNotification([FcmChannel::class]);

        $this->countDatabaseQueries();
    }

    public function tearDown(): void
    {
        $this->server->stop();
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
