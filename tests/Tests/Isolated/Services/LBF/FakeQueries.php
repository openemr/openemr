<?php

/**
 * Fake Queries used by the layout, LBF I/O, and rule repository tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF;

use OpenEMR\Services\LBF\Queries;

final class FakeQueries extends Queries
{
    /** @var list<mixed> */
    public array $queue = [];
    /** @var list<array{op:string,sql:string,binds:mixed}> */
    public array $calls = [];
    public int $insertId = 42;
    public int $transactions = 0;
    public bool $lockSucceeds = true;
    public ?\Throwable $fetchFailure = null;
    public ?\Throwable $formsFailure = null;
    public bool $unlockThrows = false;
    /** @var list<array{op:string,name:string}> */
    public array $locks = [];

    /**
     * @param array<int|string, mixed> $binds
     * @return list<array<mixed>>
     */
    public function fetchRecords(string $sql, array $binds = []): array
    {
        $this->calls[] = ['op' => 'fetch', 'sql' => $sql, 'binds' => $binds];
        if ($this->fetchFailure !== null && str_contains($sql, 'lbf_statement_rules')) {
            throw $this->fetchFailure;
        }
        if (str_contains($sql, 'FROM layout_options') && str_contains($sql, 'uor > 0')) {
            if (array_key_exists(0, $this->queue)) {
                $peek = $this->queue[0];
                if (is_array($peek) && isset($peek[0]) && is_array($peek[0]) && array_key_exists('field_id', $peek[0])) {
                    return $this->rowsFromQueueItem(array_shift($this->queue));
                }
            }
            return [
                ['field_id' => 'n', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
                ['field_id' => 'num', 'data_type' => 2, 'title' => 'Num', 'list_id' => '', 'seq' => 2, 'group_id' => '1'],
            ];
        }
        return $this->rowsFromQueueItem(array_shift($this->queue));
    }

    /**
     * @return list<array<mixed>>
     */
    private function rowsFromQueueItem(mixed $next): array
    {
        if (!is_array($next)) {
            return [];
        }
        $out = [];
        foreach ($next as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function querySingleRow(string $sql, array $params = []): mixed
    {
        $this->calls[] = ['op' => 'one', 'sql' => $sql, 'binds' => $params];
        if ($this->formsFailure !== null && str_contains($sql, 'lbf_statement_forms')) {
            $failure = $this->formsFailure;
            $this->formsFailure = null;
            throw $failure;
        }
        if (
            str_contains($sql, 'layout_group_properties')
            && str_contains($sql, 'grp_activity = 1')
            && str_contains($sql, "grp_group_id = ''")
        ) {
            if (array_key_exists(0, $this->queue)) {
                $peek = $this->queue[0];
                if ($peek === null || (is_array($peek) && array_key_exists('grp_form_id', $peek))) {
                    return array_shift($this->queue);
                }
            }
            $form = $params[0] ?? '';
            return is_string($form) ? ['grp_form_id' => $form] : null;
        }
        if ($this->queue === []) {
            return null;
        }
        return array_shift($this->queue);
    }

    /**
     * @param array<int|string, mixed> $binds
     */
    public function sqlStatementThrowException(string $sql, array $binds = []): mixed
    {
        $this->calls[] = ['op' => 'exec', 'sql' => $sql, 'binds' => $binds];
        return true;
    }

    /**
     * @param array<int|string, mixed> $binds
     */
    public function sqlInsert(string $sql, array $binds = []): int
    {
        $this->calls[] = ['op' => 'insert', 'sql' => $sql, 'binds' => $binds];
        return $this->insertId;
    }

    /**
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function inTransaction(callable $action): mixed
    {
        $this->transactions++;
        $this->calls[] = ['op' => 'tx', 'sql' => 'inTransaction', 'binds' => []];
        return $action();
    }

    /**
     * Record GET_LOCK in the fake and return the configured result.
     */
    public function acquireLock(string $name, int $timeoutSeconds = 10): bool
    {
        $this->calls[] = ['op' => 'lock', 'sql' => 'GET_LOCK', 'binds' => [$name, $timeoutSeconds]];
        $this->locks[] = ['op' => 'get', 'name' => $name];
        return $this->lockSucceeds;
    }

    /**
     * Record RELEASE_LOCK in the fake.
     */
    public function releaseLock(string $name): void
    {
        $this->calls[] = ['op' => 'unlock', 'sql' => 'RELEASE_LOCK', 'binds' => [$name]];
        $this->locks[] = ['op' => 'release', 'name' => $name];
        if ($this->unlockThrows) {
            throw new \OpenEMR\Common\Database\SqlQueryException(
                'SELECT RELEASE_LOCK(CONCAT(?, MD5(DATABASE())))',
                'RELEASE_LOCK failed',
            );
        }
    }
}
