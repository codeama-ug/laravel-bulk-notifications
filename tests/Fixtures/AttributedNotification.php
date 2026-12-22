<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

/**
 * Uses Laravel's queue attributes, which only exist in newer Laravel versions.
 */
#[Tries(5)]
#[Timeout(120)]
class AttributedNotification extends QueuedGreetingNotification {}
