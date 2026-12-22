# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - Unreleased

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
