<?php

namespace Codeama\BulkNotifications\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;

class QueuedGreetingNotification extends GreetingNotification implements ShouldQueue {}
