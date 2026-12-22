<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

use PhpBench\Model\ResultInterface;

/**
 * Database queries per revolution of an iteration. Available in reports as `result_queries_count`.
 */
final readonly class QueryCountResult implements ResultInterface
{
    public function __construct(private int $count) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): ResultInterface
    {
        return new self((int) $values['count']);
    }

    /**
     * @return array{count: int}
     */
    public function getMetrics(): array
    {
        return ['count' => $this->count];
    }

    public function getKey(): string
    {
        return 'queries';
    }
}
