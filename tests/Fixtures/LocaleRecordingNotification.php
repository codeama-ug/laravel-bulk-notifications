<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use ArrayObject;

/**
 * Records the locale that is active in every method Laravel calls while it delivers the notification.
 */
class LocaleRecordingNotification extends GreetingNotification
{
    /**
     * @param  ArrayObject<string, string>  $locales
     */
    public function __construct(private readonly ArrayObject $locales, private readonly bool $send = true)
    {
        parent::__construct(['database']);
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $this->record("shouldSend:$channel", $notifiable);

        return $this->send;
    }

    public function databaseType(object $notifiable): string
    {
        $this->record('databaseType', $notifiable);

        return 'greeting';
    }

    public function initialDatabaseReadAtValue(object $notifiable): null
    {
        $this->record('initialDatabaseReadAtValue', $notifiable);

        return null;
    }

    public function toArray(object $notifiable): array
    {
        $this->record('toArray', $notifiable);

        return parent::toArray($notifiable);
    }

    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        $this->record("afterSending:$channel", $notifiable);
    }

    private function record(string $method, object $notifiable): void
    {
        $this->locales["$method:{$notifiable->getKey()}"] = app()->getLocale();
    }
}
