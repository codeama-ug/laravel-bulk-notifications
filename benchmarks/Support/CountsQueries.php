<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

/**
 * A benchmark whose database queries are counted by the query_count executor ({@see QueryCountExecutor}).
 *
 * The executor calls resetQueryCount() right before the timed revolutions (after the before methods and the
 * warmup) and queryCount() right after them, so only the queries of the subject itself are counted.
 */
interface CountsQueries
{
    public function resetQueryCount(): void;

    public function queryCount(): int;
}
