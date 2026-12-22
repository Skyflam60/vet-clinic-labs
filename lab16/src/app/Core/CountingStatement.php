<?php
// app/Core/CountingStatement.php — подготовленный запрос, который считает свои выполнения (ГОТОВО: менять не нужно).

declare(strict_types=1);

namespace App\Core;

use PDOStatement;

final class CountingStatement extends PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        CountingPdo::$count++;
        return parent::execute($params);
    }
}
