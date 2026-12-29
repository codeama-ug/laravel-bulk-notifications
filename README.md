# Laravel Bulk Notifications

[![Tests](https://github.com/codeama-ug/laravel-bulk-notifications/actions/workflows/tests.yml/badge.svg)](https://github.com/codeama-ug/laravel-bulk-notifications/actions/workflows/tests.yml)
[![Code style](https://github.com/codeama-ug/laravel-bulk-notifications/actions/workflows/pint.yml/badge.svg)](https://github.com/codeama-ug/laravel-bulk-notifications/actions/workflows/pint.yml)
[![Static analysis](https://github.com/codeama-ug/laravel-bulk-notifications/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/codeama-ug/laravel-bulk-notifications/actions/workflows/static-analysis.yml)

## Motivation

Send one Laravel notification to many notifiables without paying for one query, one HTTP request and one queued job per recipient.

- **Database:** notifications are written with multi-row `INSERT`s.
- **Firebase Cloud Messaging:** with `laravel-notification-channels/fcm` installed, push messages are sent in batches through `Messaging::sendAll()`.
- **Queue:** queued notifications create one job per chunk of notifiables, which delivers all bulk channels, instead of one job per notifiable and channel.

Every notifiable still gets its own payload, rendered in its own locale, exactly like with Laravel's `Notification::send()`. The notification events (`NotificationSending`, `NotificationSent`, `NotificationSkipped`, `NotificationFailed`) fire as usual for every notifiable (`NotificationSkipped` only on Laravel 13.28+, which introduced it), and `shouldSend()` and `afterSending()` are called, so listeners keep working.

Channels without a bulk implementation, such as mail, fall back to Laravel's regular delivery, one by one. If the notification is queued, each notifiable gets [a job of its own](#queued-notifications) for them.

## Differences from Laravel

- **Failure scope:** an exception in a bulk channel fails the whole chunk, not just one notifiable. Use retry settings wisely. By default, a chunk job is just tried once and then fails. Channels without a bulk implementation are not affected: queued, they fail and are retried per notifiable, as in Laravel.
- **Event order:** events fire per chunk, so `NotificationSending` fires for all recipients before the first `NotificationSent`.
- **Database channel:** rows are inserted directly, so no `DatabaseNotification` model events (`creating`, `created`, `saving`, `saved`) are fired. `routeNotificationForDatabase()` must return a `MorphMany` relation (the default from `Notifiable` does). The casts and mutators of a custom notification model apply as usual.
- **Ordering:** queries are processed in primary key order, whatever their `orderBy()`.
- **Queued notifications:** `via()` is called when the job runs, not when queueing, and several queue settings are not supported for bulk channels, see [Queued notifications](#queued-notifications).

## Performance

Sending right away, `Notification::sendNow()` compared with `BulkNotification::sendNow()`:

| Channel          | Notifiables |  Laravel |   Bulk | Faster by | Queries (Laravel / Bulk) |
|------------------|------------:|---------:|-------:|----------:|-------------------------:|
| Database (MySQL) |         100 |    43 ms |  15 ms |      2.9× |                  100 / 1 |
| Database (MySQL) |       1,000 |   366 ms |  89 ms |      4.1× |                1,000 / 2 |
| Database (MySQL) |       5,000 | 1,775 ms | 418 ms |      4.2× |               5,000 / 10 |
| FCM              |         100 |    5.1 s | 0.23 s |       22× |                        – |
| FCM              |       1,000 |   50.7 s |  2.2 s |       23× |                        – |

Measured with PHP 8.3, Laravel 13 and MySQL 8.4 in Docker on Linux (AMD Ryzen 5 5600X), as the mode of 5 runs (database) or 3 runs (FCM). FCM was replaced by a local server that answers every request after 50 ms, so the FCM times scale with your real latency to Firebase. See [Benchmarking](#benchmarking) to run them yourself.

## Requirements

- PHP 8.3+
- Laravel 12+

## Installation

```bash
composer require codeama/laravel-bulk-notifications
```

The service provider is registered through package discovery.

## Usage

Inject or resolve `Codeama\BulkNotifications\BulkNotification` and use it like the `Notification` facade:

```php
use Codeama\BulkNotifications\BulkNotification;

public function handle(BulkNotification $bulkNotification): void
{
    // Queues one job per chunk of 500 users if the notification implements ShouldQueue,
    // otherwise sends right away.
    $bulkNotification->send(User::query()->where('newsletter', true), new ProductLaunched($product));

    // Always sends right away, like Notification::sendNow().
    $bulkNotification->sendNow($users, new ProductLaunched($product));
}
```

Both methods accept:

- an Eloquent query or relation, read in chunks ordered by primary key (`lazyById()` / `chunkById()`), so the recipients are never all loaded at once. The query's own `orderBy()` is dropped, because chunking by key would skip rows otherwise. Its conditions are grouped, so `orWhere()` is safe to use without a closure;
- or any iterable of notifiables, such as an already filtered collection.

Optional arguments:

| Argument     | Default | Meaning                                                                 |
|--------------|---------|-------------------------------------------------------------------------|
| `$channels`  | `null`  | Overrides the notification's `via()` for all notifiables.               |
| `$chunkSize` | `500`   | Notifiables per queued job, and per call to a bulk channel. At least 1. |

### Queued notifications

If the notification implements `ShouldQueue`, `send()` queues one `Codeama\BulkNotifications\Jobs\SendBulkNotification` job per chunk. It delivers the bulk channels itself. For every other channel, such as mail, it then queues Laravel's own `SendQueuedNotifications` job per notifiable, so a single failure or retry only concerns that notifiable.

For the chunk jobs:

- **Payload:** for a query, only the primary keys are read and queued. Each job loads its chunk again when it runs, the way Laravel restores queued models: by key, from the models' own database connection and without global scopes. So a query with `withTrashed()` or `withoutGlobalScopes()` still reaches everyone it found. Relations that the query eager loads (`with()`) or that the given models have loaded are loaded again as well, but without the constraints of `with()`.
- **`via()` timing:** `via()` is called when each chunk job runs, not when the notification is queued, so it sees the notifiables' state at that point.
- **Queue settings:** like Laravel's queued notifications, the jobs take these settings from the notification:
  - `connection`, `queue`, `delay` and `afterCommit` (or `ShouldQueueAfterCommit`);
  - `tries`, `timeout`, `maxExceptions`, `failOnTimeout`, `backoff` and `retryUntil`, as properties, or as Laravel's queue attributes (`#[Tries(3)]` etc.) on Laravel versions that have them. As in Laravel, only `backoff()` and `retryUntil()` can be methods as well;
  - `ShouldBeEncrypted`, and a failed job calls the notification's `failed()` method.
- **Not supported:**
  - a per-channel `delay` array, `withDelay()`, `viaConnections()`, `viaQueues()`, the `middleware()` method and the `$middleware` property: they are set per notifiable and channel, while one job delivers a whole chunk to all bulk channels. They do apply to the jobs of the other channels;
  - the `#[Connection]`, `#[Queue]` and `#[Delay]` attributes and queue routes (`Queue::route()`), on Laravel versions that have them: use the `connection`, `queue` and `delay` properties instead;
  - `deleteWhenMissingModels` and `countCrashesAsExceptions`;
  - message groups and deduplicators (`messageGroup`, `withMessageGroups()`, `deduplicationId()`, `withDeduplicators()`) for FIFO queues.
- **Job name:** the jobs show up as `SendBulkNotification` in Horizon and `failed_jobs`, not under the notification's class name.
- **Duplicates:** a notifiable that is given twice gets a queued notification once. `sendNow()` delivers it twice, like Laravel.
- **Notifiables:** they must be Eloquent models, because only their keys are queued. Anything else (e.g. `Notification::route(...)`) throws an `InvalidArgumentException` before any job is queued.
- **No retries by default:** unless the notification sets `tries`, a job runs once. A retry would deliver the notification again to everyone in the chunk who already got it, so a failed chunk lands in `failed_jobs` and can be retried deliberately. The worker's `--tries` option (or Horizon's `tries`) does not apply to chunk jobs; set `tries` on the notification instead.
- **Timeout:** unless the notification sets `timeout`, a job may run for 60 seconds, below the default `retry_after` of 90, whatever the worker's `--timeout`. If a chunk can take longer, lower the chunk size, or raise the notification's `timeout` together with your queue's `retry_after`.

The jobs for the other channels are Laravel's own, so retries, timeouts, `failed()` and the worker's `--tries` and `--timeout` work as usual. They are queued a bit differently, though:

- **Connection and queue:** those of the chunk job, unless `viaConnections()` or `viaQueues()` say otherwise.
- **Delay:** `withDelay()` and a per-channel `delay` array count from when the chunk job runs. A `delay` for all channels is only waited for once, by the chunk job.
- **After the bulk channels:** they are queued once all bulk channels of the chunk have succeeded, so retrying a failed chunk does not deliver them twice.
- **Not supported:** the queue attributes for connection, queue and delay, queue routes, message groups and deduplicators, as for the chunk jobs.

### Locales

The locale for each notifiable is resolved as in Laravel's `NotificationSender`: the notification's `locale()` wins, otherwise the notifiable's `HasLocalePreference::preferredLocale()`. Every bulk channel renders each notifiable inside `withLocale()`, so translations in `toDatabase()` / `toArray()` / `toFcm()` work as usual.

### Firebase Cloud Messaging

Install `laravel-notification-channels/fcm` and the FCM bulk channel is registered automatically for notifications whose `via()` returns `FcmChannel::class`:

- **Messages:** each notifiable gets its own message from `toFcm()`, rendered in its locale, and gets one message per device token from `routeNotificationForFcm()`.
- **Batching:** messages are sent in batches of 500 through `Messaging::sendAll()`. The SDK sends one HTTP/2 request per message, 25 at a time, through a Guzzle request pool.
- **Failures:** a failed message dispatches `NotificationFailed` with the channel `FcmChannel::class` and the Firebase `SendReport` in `$event->data['report']`, as the FCM channel package does. Listen to it to remove dead tokens, for example.

### Testing your notifications

While the `Notification` facade is faked (`Notification::fake()`), bulk deliveries are handed to the fake notifiable by notifiable, queued notifications included (no jobs are queued then), so the usual assertions keep working:

```php
Notification::fake();

app(BulkNotification::class)->send(User::query(), new ProductLaunched($product));

Notification::assertSentTo($user, ProductLaunched::class);
```

## Extending

### Custom bulk channels

Implement `Codeama\BulkNotifications\Contracts\BulkChannel`. It receives one chunk of `Codeama\BulkNotifications\Recipient`s at a time. Each recipient has the `notifiable` and its own copy of the `notification`, with the `id` that all channels of that notifiable share:

```php
use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Recipient;
use Illuminate\Support\Collection;
use Illuminate\Support\Traits\Localizable;

class VonageBulkChannel implements BulkChannel
{
    use Localizable;

    /**
     * @param  Collection<int, Recipient>  $recipients
     * @return array<int, mixed>
     */
    public function send(Collection $recipients): array
    {
        $messages = $recipients->map(fn (Recipient $recipient) => $this->withLocale(
            $recipient->locale(),
            fn () => $recipient->notification->toVonage($recipient->notifiable),
        ));

        // Send $messages in as few requests as the provider allows, then return
        // each recipient's response, keyed like $recipients.
        return [];
    }
}
```

Render each recipient inside `withLocale($recipient->locale(), ...)`, so it gets its own translation. Return what Laravel's regular channel would return for each recipient, keyed like `$recipients`: it is passed to `afterSending()` and `NotificationSent`. Leave out recipients without a response. Then register the channel for a channel name, e.g. in a service provider:

```php
use Codeama\BulkNotifications\BulkNotification;

public function boot(BulkNotification $bulkNotification): void
{
    $bulkNotification->extend('vonage', VonageBulkChannel::class);
}
```

### Roadmap and contributions

More bulk channels are planned, pull requests are welcome. A bulk channel implements `Codeama\BulkNotifications\Contracts\BulkChannel` (see [Custom bulk channels](#custom-bulk-channels)) and should come with tests and, if possible, a benchmark against Laravel's regular channel.

## Tests

```bash
composer install
composer test
composer lint
composer analyse
```

### Docker

`compose.yaml` runs the tests and benchmarks without a local PHP setup. Only Docker with Compose is needed:

```bash
docker compose run --rm php composer update     # once, and after changing composer.json
docker compose run --rm php composer test
docker compose run --rm bench                    # all benchmarks, against MySQL
bin/test-matrix                                  # the tests on PHP 8.3–8.5 × Laravel 12/13, lowest and newest dependencies
```

- **PHP version:** PHP 8.3, the lowest supported version. Set `PHP_VERSION` for another one, e.g. `PHP_VERSION=8.4 docker compose run --rm php composer test`. Run `composer update` once for each new version.
- **Dependencies:** the container keeps its own `vendor/` in a Docker volume per PHP version, and it never reads or writes your `composer.lock`. Installs on the host are not affected.
- **File ownership:** the container runs as UID/GID 1000. Set `DOCKER_UID` and `DOCKER_GID` if your user has other IDs.
- **Databases:** `bench` starts a throwaway MySQL 8.4 in memory. Run `docker compose down` to stop it.
- **Test matrix:** `bin/test-matrix` runs the tests like CI does, every combination with freshly resolved dependencies in a throwaway volume. Limit it with `PHP_VERSIONS`, `LARAVEL_VERSIONS` and `STABILITIES`, e.g. `PHP_VERSIONS=8.5 LARAVEL_VERSIONS=12 STABILITIES=prefer-lowest bin/test-matrix`.
- **Git hooks:** `git config core.hooksPath .githooks` enables the checks of CI before committing and pushing. `pre-commit` runs Pint on the staged PHP files, `pre-push` runs Pint, Larastan and the tests on PHP 8.3 (`CI_MATRIX=1 git push` runs the full test matrix instead). Both check the working tree, uncommitted changes included. Skip them once with `--no-verify`.
- **Arguments:** pass them to PHPBench as usual, e.g. `docker compose run --rm bench composer bench -- benchmarks/FcmChannelBench.php`.

On macOS and Windows, Docker runs in a VM, so times come out higher than on the host. Only compare runs from the same environment.

## Benchmarking

The benchmarks in `benchmarks/` use [PHPBench](https://phpbench.readthedocs.io). Each compares Laravel's `Notification` facade with `BulkNotification`:

- **`DatabaseChannelBench`**: the database channel, for 100, 1,000 and 5,000 notifiables.
- **`QueuedNotificationBench`**: queueing a `ShouldQueue` notification on Laravel's database queue driver, for 100, 1,000 and 5,000 notifiables. Only the queueing is measured, not running the jobs. With the database driver each job is one `INSERT`, so the `queries` column also shows the number of queued jobs. Bulk is measured twice: with the loaded models, like Laravel, and with a query (`benchBulkSendQuery`).
- **`FcmChannelBench`**: the FCM channel, for 100 and 1,000 notifiables with one device token each. Firebase is replaced by a local server (`benchmarks/Support/fake-fcm-server.php`) that answers every request after a fixed latency. The real SDK, Guzzle and curl are used, and no request ever reaches Google. The latency is set with `BENCH_FCM_LATENCY_MS` (default 50). Results scale with it, so set it to what you measure against FCM from your servers.

Next to time and memory, the report shows the number of database queries per send (`queries`). The count comes from a small PHPBench extension in `benchmarks/Support`: benchmarks that implement `CountsQueries` and use `#[Executor('query_count')]` get it. Only the queries of the timed subject are counted, not those of `setUp()`.

The database and queue benchmarks run against MySQL by default, because an in-memory SQLite database hides the per-query cost the bulk channel saves. A throwaway database is enough; `docker compose run --rm bench` (see [Docker](#docker)) sets one up. Without Compose:

```bash
docker run -d --rm --name bulk-notifications-bench-mysql \
    -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_DATABASE=bulk_notifications_bench \
    -p 127.0.0.1:33306:3306 mysql:8.4

BENCH_DB_PORT=33306 composer bench
```

The FCM benchmark needs no database. Run it on its own with `composer bench -- benchmarks/FcmChannelBench.php`.

The database connection is configured with environment variables:

| Variable              | Default                                              |
|-----------------------|------------------------------------------------------|
| `BENCH_DB_CONNECTION` | `mysql` (also `mariadb`, `sqlite`)                   |
| `BENCH_DB_HOST`       | `127.0.0.1`                                          |
| `BENCH_DB_PORT`       | `3306`                                               |
| `BENCH_DB_DATABASE`   | `bulk_notifications_bench` (`:memory:` for `sqlite`) |
| `BENCH_DB_USERNAME`   | `root`                                               |
| `BENCH_DB_PASSWORD`   | empty                                                |

The database and queue benchmarks drop and recreate the `users`, `notifications` and `jobs` tables, so don't point them at a database you care about.

To check a change for regressions, store a baseline first and compare against it:

```bash
composer bench -- --tag=main                     # on the baseline
composer bench -- --ref=main                     # after the change
```

Running one subject or parameter set: `composer bench -- --filter=benchBulkSendNow --variant='^1000$'`.
