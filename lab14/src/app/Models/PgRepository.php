<?php
// app/Models/PgRepository.php — общий родитель всех моделей: работа с таблицей PostgreSQL.
// Пять операций над данными: all, find, add, update, delete. Они заменяют JsonRepository из лабораторной работы №7:
// контроллеры вызывают те же методы и не замечают, что данные теперь лежат в базе.
// Конкретная модель только говорит, как называется её таблица и какие столбцы отдавать наружу.
//
// Важно: значения ВСЕГДА передаются параметрами (:имя), а не склеиваются в текст запроса (защита от SQL-инъекций).
// Имена таблицы и столбцов подставляются в текст, потому что параметром их передать нельзя; они берутся из кода,
// а не от пользователя.

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

abstract class PgRepository
{
    protected string $table;                               // имя таблицы, например 'appointments'
    protected string $columns = 'id';                      // какие столбцы отдавать наружу (без секретных и служебных)

    protected function pdo(): PDO
    {
        return Database::connection();
    }

    // Все записи по порядку номеров
    public function all(): array
    {
        return $this->pdo()->query("SELECT {$this->columns} FROM {$this->table} ORDER BY id")->fetchAll();
    }

    // Запись по номеру или null, если такой нет
    public function find(int $id): ?array
    {
        $stmt = $this->pdo()->prepare("SELECT {$this->columns} FROM {$this->table} WHERE id = :id");
        $stmt->execute(['id' => $id]);                     // значение передаётся параметром, а не склеивается с SQL
        return $stmt->fetch() ?: null;                     // fetch() вернёт false, если строки нет
    }

    // Добавляет запись. Возвращает созданную запись (RETURNING отдаёт строку с присвоенным номером).
    public function add(array $data): array
    {
        $names = array_keys($data);
        $sql = "INSERT INTO {$this->table} (" . implode(', ', $names) . ') VALUES ('
             . implode(', ', array_map(fn(string $n): string => ':' . $n, $names))
             . ") RETURNING {$this->columns}";
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(self::params($data));
        return $stmt->fetch();
    }

    // Заменяет поля записи на присланные. Возвращает новую запись или null, если такой записи нет.
    public function update(int $id, array $data): ?array
    {
        $sets = array_map(fn(string $n): string => "$n = :$n", array_keys($data));
        $stmt = $this->pdo()->prepare(
            "UPDATE {$this->table} SET " . implode(', ', $sets) . " WHERE id = :record_id RETURNING {$this->columns}"
        );
        $stmt->execute(self::params($data) + ['record_id' => $id]);
        return $stmt->fetch() ?: null;
    }

    // PDO передаёт false как пустую строку, а PostgreSQL такую строку булевым значением не считает:
    // «уволить врача» (is_active = false) падало с ошибкой 500. Найдено по событию server_error в журнале (ЛР №12).
    private static function params(array $data): array
    {
        return array_map(fn(mixed $v): mixed => is_bool($v) ? ($v ? 'true' : 'false') : $v, $data);
    }

    // Удаляет запись. Возвращает true, если запись была.
    public function delete(int $id): bool
    {
        $stmt = $this->pdo()->prepare("DELETE FROM {$this->table} WHERE id = :id");
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() > 0;                      // 0 — такой записи не было
    }
}
