<?php

namespace Tests\Unit;

use App\Support\ConcurrencyError;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConcurrencyErrorTest extends TestCase
{
    public function test_postgres_deadlock_is_retryable(): void
    {
        $error = new QueryException(
            'pgsql',
            'update "room_map_items" set "data" = ? where "id" = ?',
            [],
            new \PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected')
        );

        $this->assertTrue(ConcurrencyError::matches($error));
    }

    public function test_unrelated_query_errors_are_not_retryable(): void
    {
        $error = new QueryException(
            'pgsql',
            'select "text" from "room_chats"',
            [],
            new \PDOException('SQLSTATE[42703]: Undefined column: 7 ERROR:  column "text" does not exist')
        );

        $this->assertFalse(ConcurrencyError::matches($error));
        $this->assertFalse(ConcurrencyError::matches(new RuntimeException('JSON data invalid')));
    }
}
