<?php

namespace Codeama\BulkNotifications\Channels;

use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Recipient;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Traits\Localizable;
use RuntimeException;

/**
 * Bulk counterpart of Laravel's DatabaseChannel: makes the same notification models, but writes them with a few
 * multi-row INSERTs instead of one INSERT per notifiable.
 *
 * The models are made by the notifiable's relation, so the casts, mutators and default attributes of a custom
 * notification model apply. Like DatabaseChannel, it returns the model for every recipient. As the models are not saved
 * one by one, their events are not fired.
 */
class DatabaseBulkChannel implements BulkChannel
{
    use Localizable;

    public const int ROWS_PER_INSERT = 500;

    /**
     * SQL Server allows 2,100 parameters per statement, a few of which its driver needs itself.
     */
    protected const int SQL_SERVER_PARAMETERS = 2000;

    /**
     * @param  Collection<int, Recipient>  $recipients
     * @return array<int, Model> The created notification of every recipient, as DatabaseChannel returns it.
     *
     * @throws JsonEncodingException If a notification's data cannot be encoded.
     */
    public function send(Collection $recipients): array
    {
        /** @var array<string, non-empty-array<int, Model>> $batches the models that fit into one INSERT, by recipient key */
        $batches = [];

        foreach ($recipients as $key => $recipient) {
            $model = $this->withLocale($recipient->locale(), fn (): Model => $this->makeModel($recipient));

            // The rows of one INSERT need the same columns, but models can share a table and still differ in them.
            $batch = implode('|', [$model->getConnectionName(), $model->getTable(), ...array_keys($model->getAttributes())]);
            $batches[$batch][$key] = $model;
        }

        $responses = [];

        foreach ($batches as $models) {
            foreach (array_chunk($models, $this->rowsPerInsert(reset($models))) as $chunk) {
                $chunk[0]->getConnection()->table($chunk[0]->getTable())->insert(
                    array_map(fn (Model $model): array => $model->getAttributes(), $chunk),
                );
            }

            // The state that save() leaves a new model in.
            foreach ($models as $key => $model) {
                $model->exists = true;
                $model->wasRecentlyCreated = true;
                $responses[$key] = $model->syncOriginal();
            }
        }

        return $responses;
    }

    /**
     * The notification model that DatabaseChannel would create for the recipient, not saved yet.
     */
    protected function makeModel(Recipient $recipient): Model
    {
        $notifiable = $recipient->notifiable;
        $relation = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('database', $recipient->notification)
            : null;

        if (! $relation instanceof MorphMany) {
            throw new RuntimeException(sprintf(
                'Bulk database notifications require routeNotificationForDatabase() of [%s] to return a MorphMany relation.',
                $notifiable::class,
            ));
        }

        $model = $relation->make($this->buildPayload($recipient));

        return $model->usesTimestamps() ? $model->updateTimestamps() : $model;
    }

    /**
     * @return int<1, max>
     */
    protected function rowsPerInsert(Model $model): int
    {
        if ($model->getConnection()->getDriverName() !== 'sqlsrv') {
            return self::ROWS_PER_INSERT;
        }

        return max(1, min(self::ROWS_PER_INSERT, intdiv(self::SQL_SERVER_PARAMETERS, count($model->getAttributes()))));
    }

    /**
     * Same payload as DatabaseChannel::buildPayload().
     *
     * @return array{id: string, type: string, data: array<string, mixed>, read_at: mixed}
     */
    protected function buildPayload(Recipient $recipient): array
    {
        [$notifiable, $notification] = [$recipient->notifiable, $recipient->notification];

        // BulkNotification gives every recipient's copy an id, so a missing one is a bug in the caller.
        $id = $notification->id ?? throw new RuntimeException(sprintf(
            'The notification [%s] for a recipient has no id. Recipients must be created by BulkNotification.',
            $notification::class,
        ));

        return [
            'id' => $id,
            'type' => method_exists($notification, 'databaseType')
                ? (string) $notification->databaseType($notifiable)
                : $notification::class,
            'data' => $this->getData($notifiable, $notification),
            'read_at' => method_exists($notification, 'initialDatabaseReadAtValue')
                ? $notification->initialDatabaseReadAtValue($notifiable)
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(object $notifiable, Notification $notification): array
    {
        if (method_exists($notification, 'toDatabase')) {
            return is_array($data = $notification->toDatabase($notifiable))
                ? $data
                : $data->data;
        }

        if (method_exists($notification, 'toArray')) {
            return $notification->toArray($notifiable);
        }

        throw new RuntimeException('Notification is missing toDatabase / toArray method.');
    }
}
