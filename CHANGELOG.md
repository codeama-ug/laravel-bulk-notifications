# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- Queued notifications: channels without a bulk implementation, such as mail, are no longer delivered inside the job of the chunk. It queues Laravel's own `SendQueuedNotifications` job per notifiable for them instead. Before, one failing recipient kept the rest of the chunk from being delivered, and a retry delivered the notification again to everyone before them, including the stored database notifications. `viaConnections()`, `viaQueues()`, `withDelay()`, per-channel delays and the notification's middleware now apply to these channels.
- Notification data that cannot be encoded as JSON throws Laravel's `JsonEncodingException`, as with Laravel's database channel, instead of a `JsonException`.
- The FCM channel throws a `TypeError` for routes that Laravel's `FcmChannel` does not accept either, e.g. a collection of tokens. They were silently ignored.

### Fixed

- Queries with `orWhere()` sent the notification to the same notifiables several times, or endlessly if they filled a chunk, and could miss others. This affected `sendNow()` and queued notifications with more matches than the chunk size.
- Queued notifications loaded the notifiables from the default database connection, so models of another connection (e.g. `User::on('tenant')`) were not found, or others with the same keys were notified instead. The jobs now use the models' connection, and its write connection like Laravel.
- Queued notifications silently skipped notifiables that a global scope hides, even if the query included them, e.g. with `withTrashed()` or `withoutGlobalScopes()`.
- The database channel ignored the casts, mutators and default attributes of a custom notification model. With an `encrypted:array` cast, the data was stored unencrypted. **Rows written by 0.1.0 with such a cast are still unencrypted and cannot be read through the model.**
- `shouldSend()`, `afterSending()`, `databaseType()`, `initialDatabaseReadAtValue()`, the notifiable's routes and the notification events now run in the notifiable's locale, like in Laravel.
- `via()` can return a single channel as a string, or `null`, like in Laravel.
- `sendNow()` failed for queries with joins, because the key column was ambiguous.
- The jobs of queued notifications load the notifiables' eager loaded relations again, instead of leaving them to one query per notifiable.
- The FCM channel silently ignored `RegistrationToken` objects.
- On SQL Server, the database channel exceeded the limit of 2,100 parameters per statement with the default chunk size.
- The README said that `tries`, `timeout`, `maxExceptions` and `failOnTimeout` can be methods of the notification. As in Laravel, they are only read as properties or attributes.

## [0.1.0] - 2026-12-22

First release.

### Added

- `BulkNotification::send()` and `sendNow()` to deliver one notification to many notifiables, from an Eloquent query, a relation or any iterable.
- Bulk database channel, writing notifications with multi-row `INSERT`s.
- Bulk channel for `laravel-notification-channels/fcm`, sending messages in batches through `Messaging::sendAll()`.
- Queued notifications create one job per chunk of notifiables, with the queue settings of the notification.
- Fallback to Laravel's regular delivery for channels without a bulk implementation.
- Bulk channels fire Laravel's `NotificationSending`, `NotificationSkipped`, `NotificationSent` and `NotificationFailed` events (`NotificationSkipped` on Laravel 13.28+, which introduced it) and call `afterSending()` for every recipient, with the response of the channel: the created `DatabaseNotification` model, or the FCM send reports.
- `BulkChannel` contract and `BulkNotification::extend()` for custom bulk channels.
- Support for PHP 8.3 to 8.5 and Laravel 12 and 13.

[Unreleased]: https://github.com/codeama-ug/laravel-bulk-notifications/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/codeama-ug/laravel-bulk-notifications/releases/tag/v0.1.0
