<?php

namespace Codeama\BulkNotifications;

use Closure;
use Codeama\BulkNotifications\Channels\DatabaseBulkChannel;
use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Jobs\SendBulkNotification;
use Generator;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Illuminate\Support\Traits\Localizable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Bulk delivery of one notification to many notifiables, as a replacement for Laravel's
 * Notification::send() where that would mean one query, request or queued job per notifiable.
 *
 * `sendNow()` evaluates `via()` and `shouldSend()` per notifiable like Laravel does, but then hands
 * whole chunks of {@see Recipient}s to a {@see BulkChannel} where one is registered for the channel.
 * As in Laravel, every notifiable gets its own copy of the notification with one id for all its channels.
 * As there, all of a notifiable's delivery runs in its locale, see {@see Recipient::locale()}: the bulk channels switch to
 * it for every notifiable on their own, this class does for the events, shouldSend() and afterSending().
 * Channels without a bulk implementation fall back to Laravel's regular per-notifiable delivery; for a queued
 * notification that means one of Laravel's own jobs per notifiable and channel, queued by the job of the chunk.
 *
 * As with Laravel's facade, `sendNow()` always delivers synchronously (the notification's ShouldQueue is
 * ignored) and `send()` queues if the notification implements ShouldQueue, with one job per chunk for all bulk
 * channels instead of one per notifiable and channel. Bulk channels fire the same events as Laravel's sender for every recipient
 * (NotificationSending, NotificationSkipped from Laravel 13.28 on, NotificationSent, NotificationFailed) and call
 * afterSending(), but Sending for the whole chunk before it is sent and Sent for the whole chunk afterwards.
 *
 * While the Notification facade is faked (`Notification::fake()`), bulk deliveries, queued ones included, are
 * passed to the fake notifiable by notifiable, so the usual `Notification::assertSentTo()` assertions keep working.
 */
class BulkNotification
{
    use Localizable;

    public const int CHUNK_SIZE = 500;

    /**
     * @var array<string, class-string<BulkChannel>>
     */
    protected array $bulkChannels = [
        'database' => DatabaseBulkChannel::class,
    ];

    /**
     * The notifications that a NotificationFailed event was dispatched for during the current bulk channel call;
     * null outside of one.
     *
     * @var WeakMap<object, true>|null
     */
    protected ?WeakMap $reportedFailures = null;

    /**
     * The event dispatcher the failure listener is registered on; `Event::fake()` swaps the dispatcher.
     */
    protected ?EventDispatcher $listeningTo = null;

    public function __construct(
        protected readonly Container $container,
    ) {}

    /**
     * Bulk counterpart of Laravel's Notification::send(): delivers right away with {@see self::sendNow()},
     * unless the notification implements ShouldQueue.
     *
     * Queued notifications are split into chunks with one {@see SendBulkNotification} job each. Only the
     * notifiables' keys are queued, every job loads its chunk again. The jobs take their queue settings from the
     * notification, see {@see SendBulkNotification}.
     *
     * @param  Builder|Relation|iterable  $notifiables  A query for the notifiables, or the notifiables themselves
     *                                                  (models only, if the notification is queued).
     * @param  array<int, string>|null  $channels  Overrides the notification's via() for all notifiables.
     * @param  int  $chunkSize  Notifiables per queued job or per bulk channel call, at least 1.
     *
     * @phpstan-param  Builder<Model>|Relation<Model, Model, mixed>|iterable<object>  $notifiables
     *
     * @throws InvalidArgumentException If a queued notification is given notifiables that are not Eloquent models,
     *                                  or the chunk size is below 1.
     * @throws Throwable Whatever a channel throws, see {@see self::sendNow()}.
     */
    public function send(
        Builder|Relation|iterable $notifiables,
        Notification $notification,
        ?array $channels = null,
        int $chunkSize = self::CHUNK_SIZE,
    ): void {
        $this->ensureValidChunkSize($chunkSize);

        if ($notification instanceof ShouldQueue && ! $this->manager() instanceof NotificationFake) {
            $this->queue($notifiables, $notification, $channels, $chunkSize);
        } else {
            $this->sendNow($notifiables, $notification, $channels, $chunkSize);
        }
    }

    /**
     * Deliver the notification to a potentially large number of notifiables.
     *
     * Pass an Eloquent query to stream the notifiables from the database in chunks (lazyById),
     * so the full result set never has to be held in memory. The query's own ordering is dropped,
     * see {@see self::chunkable()}.
     *
     * @param  Builder|Relation|iterable  $notifiables  A query for the notifiables, or the notifiables themselves.
     * @param  array<int, string>|null  $channels  Overrides the notification's via() for all notifiables.
     * @param  int  $chunkSize  Notifiables handed to a bulk channel at once, at least 1.
     *
     * @phpstan-param  Builder<Model>|Relation<Model, Model, mixed>|iterable<object>  $notifiables
     *
     * @throws InvalidArgumentException If the chunk size is below 1.
     * @throws Throwable Whatever a channel throws, after NotificationFailed was dispatched for its recipients.
     */
    public function sendNow(
        Builder|Relation|iterable $notifiables,
        Notification $notification,
        ?array $channels = null,
        int $chunkSize = self::CHUNK_SIZE,
    ): void {
        $this->ensureValidChunkSize($chunkSize);

        /** @var LazyCollection<int, object> $lazy */
        $lazy = $notifiables instanceof Builder || $notifiables instanceof Relation
            ? $this->chunkable($notifiables)->lazyById($chunkSize, ...$this->keyColumn($notifiables))
            : LazyCollection::make(function () use ($notifiables): Generator {
                foreach ($notifiables as $notifiable) {
                    yield $notifiable;
                }
            });

        $manager = $this->manager();

        if ($manager instanceof NotificationFake) {
            $lazy->each(fn (object $notifiable) => $manager->sendNow($notifiable, $notification, $channels));

            return;
        }

        // Laravel's sender keeps the id of the copy and evaluates shouldSend() itself.
        $this->deliver($lazy->chunk($chunkSize), $notification, $channels, function (Recipient $recipient, string $channel) use ($manager): void {
            $manager->sendNow($recipient->notifiable, $recipient->notification, [$channel]);
        });
    }

    /**
     * Deliver one queued chunk through the bulk channels. The recipients of all other channels are not delivered to, but
     * passed to the callback.
     *
     * @internal Used by {@see SendBulkNotification}.
     *
     * @param  EloquentCollection<int, Model>  $notifiables
     * @param  array<int, string>|null  $channels  Overrides the notification's via() for all notifiables.
     * @param  Closure(Recipient, string): void  $regular  Gets the recipient and the channel.
     *
     * @throws Throwable Whatever a bulk channel throws, after NotificationFailed was dispatched for its recipients.
     */
    public function sendChunk(EloquentCollection $notifiables, Notification $notification, ?array $channels, Closure $regular): void
    {
        $manager = $this->manager();

        if ($manager instanceof NotificationFake) {
            $manager->sendNow($notifiables, $notification, $channels);

            return;
        }

        $this->deliver([$notifiables], $notification, $channels, $regular);
    }

    /**
     * Hand the recipients of every chunk to the bulk channels, and one by one to the callback for channels without a
     * bulk implementation.
     *
     * @param  iterable<iterable<object>>  $chunks
     * @param  array<int, string>|null  $channels
     * @param  Closure(Recipient, string): void  $regular
     *
     * @throws Throwable Whatever a channel throws.
     */
    protected function deliver(iterable $chunks, Notification $notification, ?array $channels, Closure $regular): void
    {
        $handlers = [];

        foreach ($chunks as $chunk) {
            foreach ($this->recipientsByChannel($chunk, $notification, $channels) as $channel => $recipients) {
                if (! isset($this->bulkChannels[$channel])) {
                    foreach ($recipients as $recipient) {
                        $regular($recipient, $channel);
                    }

                    continue;
                }

                $handlers[$channel] ??= $this->container->make($this->bulkChannels[$channel]);
                $this->sendToBulkChannel($handlers[$channel], $channel, $recipients);
            }
        }
    }

    /**
     * Hand the recipients to a bulk channel, with the hooks of Laravel's NotificationSender::sendToNotifiable():
     * if the channel throws, NotificationFailed is dispatched for every recipient that the channel has not reported
     * a failure for itself, and the exception is rethrown; otherwise every recipient's notification gets its
     * afterSending() call and NotificationSent is dispatched, both with the channel's response for that recipient.
     *
     * @param  list<Recipient>  $recipients
     *
     * @throws Throwable Whatever the bulk channel throws.
     */
    protected function sendToBulkChannel(BulkChannel $handler, string $channel, array $recipients): void
    {
        $events = $this->events();
        $this->reportedFailures = new WeakMap;

        try {
            $responses = $handler->send(Collection::make($recipients));
        } catch (Throwable $exception) {
            foreach ($recipients as $recipient) {
                if (! $this->failureWasReported($recipient->notification)) {
                    $this->withLocale($recipient->locale(), fn () => $events->dispatch(new NotificationFailed(
                        $recipient->notifiable,
                        $recipient->notification,
                        $channel,
                        ['exception' => $exception],
                    )));
                }
            }

            throw $exception;
        } finally {
            $this->reportedFailures = null;
        }

        foreach ($recipients as $key => $recipient) {
            [$notifiable, $notification, $response] = [$recipient->notifiable, $recipient->notification, $responses[$key] ?? null];

            $this->withLocale($recipient->locale(), function () use ($events, $notifiable, $notification, $channel, $response): void {
                if (method_exists($notification, 'afterSending')) {
                    $notification->afterSending($notifiable, $channel, $response);
                }

                $events->dispatch(new NotificationSent($notifiable, $notification, $channel, $response));
            });
        }
    }

    /**
     * Laravel's NotificationSender::shouldSendNotification(): the notification's shouldSend(), then the
     * NotificationSending event, whose listeners can cancel the delivery by returning false. Dispatches
     * NotificationSkipped (Laravel 13.28+) if one of them does.
     */
    protected function shouldSend(EventDispatcher $events, Recipient $recipient, string $channel): bool
    {
        [$notifiable, $notification] = [$recipient->notifiable, $recipient->notification];

        $shouldSend = (! method_exists($notification, 'shouldSend') || $notification->shouldSend($notifiable, $channel) !== false)
            && $events->until(new NotificationSending($notifiable, $notification, $channel)) !== false;

        // NotificationSkipped was added in Laravel 13.28; older senders skip without an event.
        if (! $shouldSend && class_exists(NotificationSkipped::class)) {
            $events->dispatch(new NotificationSkipped($notifiable, $notification, $channel));
        }

        return $shouldSend;
    }

    protected function failureWasReported(object $notification): bool
    {
        return isset($this->reportedFailures[$notification]);
    }

    /**
     * The event dispatcher, listening for the NotificationFailed events that bulk channels dispatch themselves,
     * so {@see self::sendToBulkChannel()} does not report those recipients twice (Laravel's sender does the same).
     */
    protected function events(): EventDispatcher
    {
        $events = $this->container->make(EventDispatcher::class);

        if ($this->listeningTo !== $events) {
            $events->listen(NotificationFailed::class, function (NotificationFailed $event): void {
                if ($this->reportedFailures !== null) {
                    $this->reportedFailures[$event->notification] = true;
                }
            });

            $this->listeningTo = $events;
        }

        return $events;
    }

    /**
     * Register (or replace) the bulk implementation for a channel.
     *
     * @param  string  $channel  The channel name as returned by a notification's via(), e.g. 'database'.
     * @param  class-string<BulkChannel>  $bulkChannel
     */
    public function extend(string $channel, string $bulkChannel): static
    {
        $this->bulkChannels[$channel] = $bulkChannel;

        return $this;
    }

    /**
     * Split the recipients into chunks and queue one {@see SendBulkNotification} job per chunk.
     * For a query only the primary keys are read here, ordered by key (the query's own ordering is dropped).
     *
     * @param  Builder|Relation|iterable  $notifiables  A query for the notifiable models, or the models.
     * @param  array<int, string>|null  $channels  Overrides the notification's via() for all notifiables.
     * @param  int<1, max>  $chunkSize  Notifiables per queued job.
     *
     * @phpstan-param  Builder<Model>|Relation<Model, Model, mixed>|iterable<object>  $notifiables
     *
     * @throws InvalidArgumentException
     */
    protected function queue(
        Builder|Relation|iterable $notifiables,
        Notification $notification,
        ?array $channels = null,
        int $chunkSize = self::CHUNK_SIZE,
    ): void {
        if (! $notifiables instanceof Builder && ! $notifiables instanceof Relation) {
            /** @var array<string, Model> $models the first model of every group: one class on one connection */
            $models = [];

            /** @var array<string, list<int|string>> $keys */
            $keys = [];

            /** @var array<string, array<string, int>> $relations the names of the loaded relations, as keys */
            $relations = [];

            // All keys are collected before the first job is dispatched, so an invalid notifiable queues nothing.
            foreach ($notifiables as $notifiable) {
                if (! $notifiable instanceof Model) {
                    throw new InvalidArgumentException(sprintf(
                        'Queued bulk notifications require Eloquent models as notifiables, [%s] given.',
                        get_debug_type($notifiable),
                    ));
                }

                $group = $notifiable::class.'|'.$notifiable->getConnectionName();
                $models[$group] ??= $notifiable;
                $keys[$group][] = $notifiable->getKey();
                $relations[$group] = ($relations[$group] ?? []) + array_flip($notifiable->getQueueableRelations());
            }

            foreach ($models as $group => $model) {
                foreach (array_chunk(array_unique($keys[$group]), $chunkSize) as $chunk) {
                    $this->dispatchChunk($model, $chunk, array_keys($relations[$group]), $notification, $channels);
                }
            }

            return;
        }

        $query = $notifiables instanceof Relation ? $notifiables->getQuery() : $notifiables;
        $model = $query->getModel();
        $relations = array_keys($query->getEagerLoads());

        $this->chunkable($query)
            ->setEagerLoads([])
            ->select($model->getQualifiedKeyName())
            ->chunkById($chunkSize, function (EloquentCollection $chunk) use ($model, $relations, $notification, $channels): void {
                $this->dispatchChunk($model, $chunk->modelKeys(), $relations, $notification, $channels);
            }, ...$this->keyColumn($query));
    }

    /**
     * The column to chunk a query by and its name in the results. Qualified, as a query with joins can have several
     * columns of that name.
     *
     * @param  Builder<Model>|Relation<Model, Model, mixed>  $query
     * @return array{string, string}
     */
    protected function keyColumn(Builder|Relation $query): array
    {
        $model = $query->getModel();

        return [$model->getQualifiedKeyName(), $model->getKeyName()];
    }

    /**
     * A copy of the query that can be read in chunks by key and still finds every row of the original once.
     *
     * Chunking by key adds an `and id > ?` for every chunk. Without a group around the query's own conditions, it would
     * only apply to the last one of `a or b`, so rows matching `a` would be found again in every chunk, endlessly if
     * they fill one. The query's own ordering is dropped, because rows would be skipped unless they are ordered by key.
     *
     * @template TQuery of Builder<Model>|Relation<Model, Model, mixed>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    protected function chunkable(Builder|Relation $query): Builder|Relation
    {
        $query = clone $query;
        $query->reorder();

        $base = $query instanceof Relation ? $query->getBaseQuery() : $query->getQuery();

        $conditions = $base->forNestedWhere()->mergeWheres($base->wheres, $base->getRawBindings()['where']);

        $base->wheres = [];
        $base->setBindings([])->addNestedWhereQuery($conditions);

        return $query;
    }

    /**
     * @phpstan-assert int<1, max> $chunkSize
     *
     * @throws InvalidArgumentException
     */
    protected function ensureValidChunkSize(int $chunkSize): void
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException("The chunk size must be at least 1, [$chunkSize] given.");
        }
    }

    /**
     * The facade's current instance, so a `Notification::fake()` swapped in after construction is respected.
     */
    protected function manager(): Dispatcher
    {
        return $this->container->make(ChannelManager::class);
    }

    /**
     * @param  Model  $model  Any model of the chunk's class and connection, the job loads the notifiables like it.
     * @param  array<int, int|string>  $ids
     * @param  list<string>  $relations  The relations to load with the notifiables.
     * @param  array<int, string>|null  $channels
     */
    protected function dispatchChunk(Model $model, array $ids, array $relations, Notification $notification, ?array $channels): void
    {
        $this->container->make(BusDispatcher::class)->dispatch(
            new SendBulkNotification($model::class, $ids, $notification, $channels, $model->getConnectionName(), $relations),
        );
    }

    /**
     * Evaluate via() for every notifiable and give each one its own copy of the notification, like Laravel's
     * NotificationSender: one id per notifiable, shared by all its channels, unless the notification has one already.
     *
     * {@see self::shouldSend()} is evaluated here for bulk channels only. For the others Laravel's sender does all of
     * that, so it still happens once per notifiable and channel.
     *
     * @param  iterable<object>  $notifiables
     * @param  array<int, string>|null  $channels
     * @return array<string, list<Recipient>>
     */
    protected function recipientsByChannel(iterable $notifiables, Notification $notification, ?array $channels): array
    {
        $grouped = [];
        $events = $this->events();

        foreach ($notifiables as $notifiable) {
            $via = $channels ?: (method_exists($notification, 'via')
                ? $notification->via($notifiable)
                : throw new RuntimeException(sprintf('Notification [%s] is missing a via method.', $notification::class)));

            $id = (string) Str::uuid();

            // As in Laravel, via() may also return a single channel or null.
            foreach ((array) $via as $channel) {
                // Anonymous notifiables have no database to store notifications in, Laravel skips them as well.
                if ($notifiable instanceof AnonymousNotifiable && $channel === 'database') {
                    continue;
                }

                $copy = clone $notification;
                $copy->id = $copy->id ?: $id;
                $recipient = new Recipient($notifiable, $copy);

                if (! isset($this->bulkChannels[$channel])
                    || $this->withLocale($recipient->locale(), fn (): bool => $this->shouldSend($events, $recipient, $channel))) {
                    $grouped[$channel][] = $recipient;
                }
            }
        }

        return $grouped;
    }
}
