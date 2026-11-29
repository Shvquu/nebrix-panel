<?php

declare(strict_types=1);

namespace Nebrix\Tests\Support;

/**
 * Query-count regression checks for DatabaseTestCase/FeatureTestCase:
 * counts the statements a callback runs through the application's
 * Connection (Connection::listen()).
 */
trait CountsQueries
{
    /**
     * @template T
     * @param callable(): T $callback
     * @return array{0: T, 1: list<string>} the callback's result and the SQL of every statement
     */
    protected function recordQueries(callable $callback): array
    {
        $queries = [];
        $this->db->listen(static function (string $sql) use (&$queries): void {
            $queries[] = (string) preg_replace('/\s+/', ' ', $sql);
        });
        try {
            $result = $callback();
        } finally {
            $this->db->listen(null);
        }

        return [$result, $queries];
    }

    /**
     * Fails when the callback runs more than $max statements (the message
     * lists them, so an N+1 regression is easy to find).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function assertQueryCountAtMost(int $max, callable $callback, string $message = ''): mixed
    {
        [$result, $queries] = $this->recordQueries($callback);
        self::assertLessThanOrEqual($max, count($queries), trim($message . "\n" . sprintf('%d statements (at most %d expected):', count($queries), $max) . "\n" . implode("\n", array_map(static fn (string $q): string => '  ' . mb_substr($q, 0, 200), $queries))));

        return $result;
    }
}
