<?php

namespace Codeama\BulkNotifications\Channels;

use Codeama\BulkNotifications\Contracts\BulkChannel;
use Codeama\BulkNotifications\Recipient;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Traits\Localizable;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\FirebaseException;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\RegistrationTokens;
use Kreait\Firebase\Messaging\SendReport;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use RuntimeException;

/**
 * Bulk counterpart of the {@see FcmChannel} channel.
 *
 * Every notifiable gets its own message from toFcm(), translated in its locale (see Recipient::locale()),
 * so recipients do not need to share the same payload. All messages are sent through Messaging::sendAll(), the SDK
 * sends one HTTP/2 request per token, 25 at a time, through a Guzzle request pool.
 *
 * As with FcmChannel, every notifiable's message goes to all of its tokens, also to tokens that other notifiables
 * share. Failures dispatch NotificationFailed under the FcmChannel name, just like the package does. Like FcmChannel,
 * it returns a collection of MulticastSendReports for every recipient with tokens, and null for the others.
 */
class FcmBulkChannel implements BulkChannel
{
    use Localizable;

    public const int MESSAGES_PER_REQUEST = FcmChannel::TOKENS_PER_REQUEST;

    public function __construct(protected readonly Dispatcher $events, protected readonly Messaging $client) {}

    /**
     * @param  Collection<int, Recipient>  $recipients
     * @return array<int, Collection<int, MulticastSendReport>> The send reports of every recipient that had tokens.
     *
     * @throws MessagingException
     * @throws FirebaseException
     */
    public function send(Collection $recipients): array
    {
        /** @var array<int, Messaging> $clients as each notification could pick their own client */
        $clients = [];

        /** @var array<int, list<FcmMessage>> $messages grouped by client */
        $messages = [];

        /** @var array<int, list<int>> $keys the recipient's key for every message, grouped by client */
        $keys = [];

        // prepare messages
        foreach ($recipients as $key => $recipient) {
            [$notifiable, $notification] = [$recipient->notifiable, $recipient->notification];

            [$tokens, $message] = $this->withLocale($recipient->locale(), function () use ($notifiable, $notification): array {
                $tokens = $this->tokens($notifiable, $notification);

                return [$tokens, $tokens === [] ? null : $this->message($notifiable, $notification)];
            });

            if ($message === null) {
                continue;
            }

            $client = $message->client ?? $this->client;
            $clientId = spl_object_id($client);

            $clients[$clientId] = $client;

            // handle notifiable with one or multiple tokens
            foreach ($tokens as $token) {
                $messages[$clientId][] = (clone $message)->token($token);
                $keys[$clientId][] = $key;
            }
        }

        /** @var array<int, list<SendReport>> $reportsByKey */
        $reportsByKey = [];

        // send and issue events for failed notifications
        foreach ($clients as $clientId => $client) {
            foreach (array_chunk($messages[$clientId], self::MESSAGES_PER_REQUEST) as $chunk => $messageChunk) {
                // sendAll() reports in the order of the messages, so a shared token still maps to its own recipient.
                foreach (array_values($client->sendAll($messageChunk)->getItems()) as $index => $report) {
                    $key = $keys[$clientId][$chunk * self::MESSAGES_PER_REQUEST + $index];
                    $reportsByKey[$key][] = $report;

                    if ($report->isFailure()) {
                        $recipient = $recipients[$key];

                        $this->withLocale($recipient->locale(), fn () => $this->events->dispatch(new NotificationFailed(
                            $recipient->notifiable,
                            $recipient->notification,
                            FcmChannel::class,
                            ['report' => $report],
                        )));
                    }
                }
            }
        }

        return array_map(
            fn (array $reports): Collection => Collection::make([MulticastSendReport::withItems($reports)]),
            $reportsByKey,
        );
    }

    /**
     * The notifiable's device tokens. The SDK takes strings and RegistrationToken objects, and throws a TypeError for
     * anything else, as it does with FcmChannel. Empty tokens are left out, duplicates are not.
     *
     * @return list<non-empty-string>
     */
    protected function tokens(object $notifiable, Notification $notification): array
    {
        $route = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('fcm', $notification)
            : null;

        $tokens = array_filter(Arr::wrap($route), fn (mixed $token): bool => $token !== null && $token !== '');

        // The SDK does not accept an empty list.
        return $tokens === [] ? [] : RegistrationTokens::fromValue($tokens)->asStrings();
    }

    protected function message(object $notifiable, Notification $notification): FcmMessage
    {
        return method_exists($notification, 'toFcm')
            ? $notification->toFcm($notifiable)
            : throw new RuntimeException(sprintf('Notification [%s] is missing a toFcm method.', $notification::class));
    }
}
