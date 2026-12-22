<?php

namespace Codeama\BulkNotifications\Channels;

use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Recipient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Traits\Localizable;
use JsonException;
use RuntimeException;

/**
 * Bulk counterpart of Laravel's DatabaseChannel: builds the same rows, but writes them with a few multi-row INSERTs
 * instead of one INSERT per notifiable.
 *
 * Like DatabaseChannel, it returns the created notification model for every recipient, built from the inserted row
 * without another query. Model events of DatabaseNotification are not fired.
 */
class DatabaseBulkChannel implements BulkChannel
{
    use Localizable;

    public const int ROWS_PER_INSERT = 500;

    /**
     * @param  Collection<int, Recipient>  $recipients
     * @return array<int, Model> The created notification of every recipient, as DatabaseChannel returns it.
     *
     * @throws JsonException
     */
    public function send(Collection $recipients): array
    {
        $now = Date::now();

        /** @var array<string, array{model: Model, rows: array<int, array<string, mixed>>, keys: list<int>}> $batches */
        $batches = [];

        foreach ($recipients as $key => $recipient) {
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

            $model = $relation->getRelated();
            $payload = $this->buildPayload($recipient);

            $row = [
                ...$payload,
                $relation->getMorphType() => $relation->getMorphClass(),
                $relation->getForeignKeyName() => $relation->getParentKey(),
                'data' => json_encode($payload['data'], JSON_THROW_ON_ERROR),
                'read_at' => $payload['read_at'] === null ? null : $model->fromDateTime($payload['read_at']),
            ];

            if ($model->usesTimestamps()) {
                $row[$model->getCreatedAtColumn()] = $model->fromDateTime($now);
                $row[$model->getUpdatedAtColumn()] = $model->fromDateTime($now);
            }

            $table = $model->getConnectionName().'|'.$model->getTable();
            $batches[$table]['model'] ??= $model;
            $batches[$table]['rows'][] = $row;
            $batches[$table]['keys'][] = $key;
        }

        $responses = [];

        foreach ($batches as ['model' => $model, 'rows' => $rows, 'keys' => $keys]) {
            foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
                $model->getConnection()->table($model->getTable())->insert($chunk);
            }

            foreach ($rows as $index => $row) {
                // Not newFromBuilder(), which would fire the model's "retrieved" event.
                $notification = $model->newInstance([], true)->setRawAttributes($row, true);
                $notification->wasRecentlyCreated = true;

                $responses[$keys[$index]] = $notification;
            }
        }

        return $responses;
    }

    /**
     * Same payload as DatabaseChannel::buildPayload(), with the data translated in the notifiable's locale.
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
            'data' => $this->withLocale($recipient->locale(), fn () => $this->getData($notifiable, $notification)),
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
