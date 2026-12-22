<?php
// app/Core/CountingPdo.php — обычный PDO, который считает запросы (ГОТОВО: менять не нужно).
// Запросы, выполненные через prepare()+execute(), считает CountingStatement; здесь считаются exec() и query().

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

final class CountingPdo extends PDO
{
    public static int $count = 0;

    public function exec(string $statement): int|false
    {
        self::$count++;
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        self::$count++;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
