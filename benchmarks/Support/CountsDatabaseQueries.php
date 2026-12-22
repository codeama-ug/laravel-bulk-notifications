<?php

namespace Codeama\BulkNotifications\Benchmarks\Support;

use Illuminate\Support\Facades\DB;

/**
 * {@see CountsQueries} for Laravel's database connections. Call countDatabaseQueries() once the app is booted.
 */
trait CountsDatabaseQueries
{
    private int $queries = 0;

    public function resetQueryCount(): void
    {
        $this->queries = 0;
    }

    public function queryCount(): int
    {
        return $this->queries;
    }

    private function countDatabaseQueries(): void
    {
        DB::listen(function (): void {
            $this->queries++;
        });
    }
}
