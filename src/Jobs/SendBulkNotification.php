<?php

namespace Codeama\BulkNotifications\Jobs;

use Codeama\BulkNotifications\BulkNotification;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Date;
use ReflectionAttribute;
use ReflectionClass;
use Throwable;

/**
 * Delivers one chunk of a queued bulk notification, see {@see BulkNotification::send()}.
 *
 * Like Laravel's SendQueuedNotifications, the job takes its settings from the notification: connection, queue,
 * delay (not a per-channel array), afterCommit / ShouldQueueAfterCommit, tries, timeout, maxExceptions,
 * failOnTimeout, backoff, retryUntil and ShouldBeEncrypted, as properties, or as Laravel's queue attributes
 * (#[Tries(3)] etc.) where the Laravel version has them. Only backoff() and retryUntil() can be methods as well. A failed
 * job calls the notification's failed().
 */
class SendBulkNotification implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Unless the notification says otherwise, a chunk runs once: retrying would deliver the notification again to
     * everyone in the chunk who already got it, so a failed chunk lands in failed_jobs and can be retried deliberately.
     */
    public const int DEFAULT_TRIES = 1;

    /**
     * Unless the notification says otherwise. Stays below the default retry_after of 90 seconds, so a slow chunk is
     * never picked up twice. Channels without a bulk implementation (e.g. mail) still deliver one by one, so lower
     * the chunk size or raise the notification's timeout (and retry_after) if a chunk can take longer.
     */
    public const int DEFAULT_TIMEOUT = 60;

    public ?int $tries;

    public ?int $timeout;

    public ?int $maxExceptions;

    public bool $failOnTimeout;

    public bool $shouldBeEncrypted;

    /**
     * @param  class-string<Model>  $model
     * @param  array<int, int|string>  $ids
     * @param  array<int, string>|null  $channels
     * @param  string|null  $modelConnection  The notifiables' database connection ($connection is the queue connection).
     * @param  list<string>  $relations  The relations to load with the notifiables.
     */
    public function __construct(
        public readonly string $model,
        public readonly array $ids,
        public readonly Notification $notification,
        public readonly ?array $channels = null,
        public readonly ?string $modelConnection = null,
        public readonly array $relations = [],
    ) {
        $this->tries = $this->notificationSetting('tries', 'Tries') ?? self::DEFAULT_TRIES;
        $this->timeout = $this->notificationSetting('timeout', 'Timeout') ?? self::DEFAULT_TIMEOUT;
        $this->maxExceptions = $this->notificationSetting('maxExceptions', 'MaxExceptions');
        $this->failOnTimeout = $this->notificationSetting('failOnTimeout', 'FailOnTimeout') ?? false;
        $this->shouldBeEncrypted = $notification instanceof ShouldBeEncrypted;

        // The queue settings come from the Queueable trait, which a notification does not have to use.
        if (property_exists($notification, 'connection')) {
            $this->onConnection($notification->connection);
        }

        if (property_exists($notification, 'queue')) {
            $this->onQueue($notification->queue);
        }

        if (property_exists($notification, 'afterCommit')) {
            $this->afterCommit = $notification->afterCommit;
        }

        if (property_exists($notification, 'delay') && ! is_array($notification->delay)) {
            $this->delay($notification->delay);
        }

        if ($notification instanceof ShouldQueueAfterCommit) {
            $this->afterCommit = true;
        }
    }

    /**
     * Loads the chunk with the code that restores the models of Laravel's own queued notifications: from the connection
     * they came from (its write connection, as a replica may lag behind) and without global scopes, which were up to the
     * query that selected the notifiables.
     *
     * @throws Throwable Whatever a channel throws, so the queue fails or retries the job.
     */
    public function handle(BulkNotification $bulkNotification): void
    {
        // Laravel 12 does not load the relations of a restored collection, so they are left to loadMissing().
        $notifiables = $this->restoreCollection(new ModelIdentifier($this->model, $this->ids, [], $this->modelConnection))
            ->loadMissing($this->relations);

        $bulkNotification->sendNow(
            $notifiables,
            $this->notification,
            $this->channels,
            max(count($this->ids), 1),
        );
    }

    /**
     * Seconds to wait before retrying, from the notification's backoff() or backoff setting.
     */
    public function backoff(): mixed
    {
        return method_exists($this->notification, 'backoff')
            ? $this->notification->backoff()
            : $this->notificationSetting('backoff', 'Backoff');
    }

    /**
     * The time after which the job is no longer retried, from the notification's retryUntil() or retryUntil setting.
     */
    public function retryUntil(): ?DateTimeInterface
    {
        if (method_exists($this->notification, 'retryUntil')) {
            return $this->notification->retryUntil();
        }

        if (isset($this->notification->retryUntil)) {
            return $this->notification->retryUntil;
        }

        $retryFor = $this->notificationSetting(null, 'RetryFor');

        return $retryFor === null ? null : Date::now()->addSeconds($retryFor);
    }

    public function failed(Throwable $exception): void
    {
        if (method_exists($this->notification, 'failed')) {
            $this->notification->failed($exception);
        }
    }

    /**
     * A queue setting of the notification: the property if it is set, otherwise Laravel's queue attribute of that
     * name (Illuminate\Queue\Attributes\*, on Laravel versions that have them), on the class or one of its parents.
     */
    protected function notificationSetting(?string $property, string $attribute): mixed
    {
        if ($property !== null && isset($this->notification->{$property})) {
            return $this->notification->{$property};
        }

        $attributeClass = 'Illuminate\\Queue\\Attributes\\'.$attribute;

        if (! class_exists($attributeClass)) {
            return null;
        }

        for ($class = new ReflectionClass($this->notification); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getAttributes($attributeClass, ReflectionAttribute::IS_INSTANCEOF) as $reflection) {
                $values = get_object_vars($reflection->newInstance());

                return $values === [] ? true : reset($values);
            }
        }

        return null;
    }
}
