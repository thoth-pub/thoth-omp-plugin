<?php

/**
 * @file plugins/generic/thoth/classes/services/ThothContributorLock.php
 *
 * Copyright (c) 2024-2026 Lepidus Tecnologia
 * Copyright (c) 2024-2026 Thoth
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\generic\thoth\classes\services;

use Illuminate\Database\Connection;

final class ThothContributorLock
{
    private const LOCK_NAMESPACE = 'thoth:contributors';

    private Connection $connection;
    private int $contextId;

    public function __construct(Connection $connection, int $contextId)
    {
        $this->connection = $connection;
        $this->contextId = $contextId;
    }

    /** Serialize the remote lookup and mutation of contributors shared by books in this press. */
    public function run(callable $operation)
    {
        if ($this->connection->transactionLevel() > 0) {
            return $this->withLock($operation);
        }

        // Keep acquisition and release on the same database session when connections are pooled.
        return $this->connection->transaction(fn () => $this->withLock($operation));
    }

    private function withLock(callable $operation)
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $key = [self::LOCK_NAMESPACE, $this->contextId];
            $this->connection->selectOne('SELECT pg_advisory_lock(hashtext(?), ?)', $key, false);
            try {
                // Roll back a failed SQL statement to a savepoint before releasing the session lock.
                $this->connection->beginTransaction();
                try {
                    $result = $operation();
                } catch (\Throwable $error) {
                    $this->connection->rollBack();
                    throw $error;
                }
                $this->connection->commit();
                return $result;
            } finally {
                $this->connection->selectOne('SELECT pg_advisory_unlock(hashtext(?), ?)', $key, false);
            }
        }

        $key = self::LOCK_NAMESPACE . ':' . sha1($this->connection->getDatabaseName() . ':' . $this->contextId);
        $result = $this->connection->selectOne(
            'SELECT GET_LOCK(?, @@innodb_lock_wait_timeout) AS acquired',
            [$key],
            false
        );
        if ((int) $result->acquired !== 1) {
            throw new \RuntimeException('Could not acquire the Thoth contributor lock.');
        }

        try {
            return $operation();
        } finally {
            $this->connection->selectOne('SELECT RELEASE_LOCK(?)', [$key], false);
        }
    }
}
