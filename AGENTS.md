# AGENTS.md

Guidance for AI coding agents working on this repository. Humans: see README.md.

## What this is

A Laravel package (`codeama/laravel-bulk-notifications`) that sends one notification to many notifiables: multi-row
`INSERT`s for the database channel, batched FCM requests, and one queued job per chunk instead of one per notifiable.
Supported: PHP 8.3–8.5, Laravel 12 and 13. Don't use language features newer than PHP 8.3.

## Layout

- `src/BulkNotification.php`: entry point. `send()` / `sendNow()`, chunking, grouping by channel, fallback to
  Laravel's regular delivery for channels without a bulk implementation.
- `src/Recipient.php`: one notifiable plus its own copy of the notification; `locale()` resolves its locale.
- `src/Contracts/BulkChannel.php`: the contract every bulk channel implements. `send(Collection<int, Recipient>)`.
- `src/Channels/`: `DatabaseBulkChannel`, `FcmBulkChannel`.
- `src/Jobs/SendBulkNotification.php`: the queued job for one chunk; takes its queue settings from the notification,
  delivers the bulk channels and queues Laravel's own job per notifiable for all other channels.
- `tests/`: PHPUnit with Orchestra Testbench and in-memory SQLite. Fixtures in `tests/Fixtures/`.
- `benchmarks/`: PHPBench, against MySQL. `benchmarks/Support/` has the query counter and a fake FCM server.

## Commands

Everything runs in Docker, no local PHP needed (see "Tests" › "Docker" in README.md):

```bash
docker compose run --rm php composer update   # once, and after changing composer.json
docker compose run --rm php composer test     # PHPUnit
docker compose run --rm php composer lint     # Pint, fixes the code style
docker compose run --rm php composer analyse  # Larastan, level 8 on src/
docker compose run --rm bench                 # all benchmarks, starts MySQL
bin/test-matrix                               # the CI test matrix: PHP 8.3–8.5 × Laravel 12/13 × lowest/newest
```

Set `PHP_VERSION=8.4` (or `8.5`) to run on another PHP version. Before finishing a change, run the tests, Pint and
Larastan; CI runs all three, the tests on PHP 8.3–8.5 × Laravel 12/13 with the lowest and newest dependencies
(`bin/test-matrix` runs the same locally, about a minute with a warm cache).

Git hooks in `.githooks/` (enabled with `git config core.hooksPath .githooks`) run Pint before every commit and
Pint, Larastan and the tests before every push. Fix what they report; don't bypass them with `--no-verify`.

## Rules

- **Behave like Laravel.** Match `Illuminate\Notifications\NotificationSender` and `SendQueuedNotifications` wherever
  possible: locale resolution, one notification id per notifiable shared by all its channels, `shouldSend()`, the
  notification events, `afterSending()`, skipping the database channel for anonymous notifiables, the queue settings
  of the notification. Read the Laravel source in `vendor/laravel/framework` instead of assuming.
- **Document every difference** from Laravel in the "Differences from Laravel" section of README.md.
- **Never change the given notification.** Bulk channels work on the `Recipient`'s copy.
- **Every bug fix gets a regression test** that fails without the fix.
- **Update `CHANGELOG.md`** under `[Unreleased]` for user-facing changes, and README.md where behaviour changes.
- **Code style is Pint's Laravel preset** (`pint.json` turns off `explicit_string_variable`, so write `"$var"`,
  not `"{$var}"`). Don't hand-format against it; run `composer lint`.
- **Types:** Larastan runs at level 8 on `src/`. PhpStorm can't parse some generic types (e.g. `iterable<object>`);
  then write a plain `@param` for PhpStorm and a `@phpstan-param` with the generic type.
- **Don't commit `composer.lock`.** This is a library; CI resolves dependencies fresh.
- **The `BulkChannel` contract is public API.** Changing it is a breaking change once released.

## Adding a bulk channel

1. Implement `BulkChannel`. Render each recipient inside `withLocale($recipient->locale(), ...)` (trait
   `Illuminate\Support\Traits\Localizable`) and use `$recipient->notification`, never a shared notification.
2. Send in as few requests as the provider allows, and dispatch `NotificationFailed` for failed recipients the way
   the channel's own Laravel package does. Return each recipient's response, keyed like the recipients, in the shape
   the package's own channel returns; `BulkNotification` fires the other events with it.
3. If the channel's package is optional, add it to `require-dev` and `suggest` in composer.json, and register the
   bulk channel in `BulkNotificationServiceProvider` only when the package is installed (see the FCM channel).
4. Add tests next to `tests/FcmBulkChannelTest.php`, and ideally a benchmark against Laravel's regular channel.
5. Document the channel in README.md.

## Benchmarks

- The README's "Performance" tables come from full runs (`docker compose run --rm bench`), never from quick runs
  with fewer iterations. Say what they were measured with when you update them.
- The fake FCM server speaks HTTP/1.1 only; `FakeFcmServer` downgrades the SDK's HTTP/2 requests so they run
  concurrently, as they would against Firebase. Keep that in mind when FCM numbers change unexpectedly.

## Releasing

1. In CHANGELOG.md, turn `[Unreleased]` into `## [X.Y.Z] - YYYY-MM-DD` with a new empty `[Unreleased]` above it,
   and update the link references at the bottom.
2. Commit, tag with `git tag -a vX.Y.Z -m "X.Y.Z"`, and push the commit and the tag.
3. The Release workflow creates the GitHub release with the notes of that section; it fails if the section is
   missing or has no date. For a tag that already exists, run it by hand: `gh workflow run release.yml -f tag=vX.Y.Z`.
