<?php

namespace App\Support;

use Illuminate\Database\DeadlockException;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

class ConcurrencyError
{
    public static function matches(Throwable $error): bool
    {
        if ($error instanceof DeadlockException) {
            return true;
        }

        if ($error instanceof PDOException && in_array((string) $error->getCode(), ['40001', '40P01'], true)) {
            return true;
        }

        $previous = $error->getPrevious();
        if ($previous instanceof Throwable && $previous !== $error && self::matches($previous)) {
            return true;
        }

        return Str::contains($error->getMessage(), [
            'Deadlock found when trying to get lock',
            'deadlock detected',
            'The database file is locked',
            'database is locked',
            'database table is locked',
            'A table in the database is locked',
            'has been chosen as the deadlock victim',
            'Lock wait timeout exceeded; try restarting transaction',
            'WSREP detected deadlock/conflict and aborted the transaction. Try restarting the transaction',
        ]);
    }
}
