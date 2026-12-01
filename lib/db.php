<?php

function db()
{
    static $pdo = null;

    if ($pdo === null) {
        $file = __DIR__ . '/../data/app.sqlite';
        if (!file_exists($file)) {
            die('База не создана. Запустите: php bin/reset-db.php');
        }
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 2000');
    }

    return $pdo;
}

/**
 * Выполняет операцию в транзакции SQLite и откатывает её при ошибке.
 *
 * Для записи блокировка берётся до первого чтения. Так пересчёт счетов и выгрузка
 * в 1С работают с данными, которые другой запрос не изменит до фиксации.
 */
function sqlite_transaction(PDO $db, callable $work, bool $write = false): mixed
{
    $db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        try {
            $db->exec('ROLLBACK');
        } catch (PDOException $rollback_error) {
            error_log($rollback_error->getMessage());
        }
        throw $error;
    }
}

function sqlite_busy(Throwable $error): bool
{
    // Младший байт расширенного кода SQLite содержит основной код ошибки.
    return $error instanceof PDOException && in_array(((int)($error->errorInfo[1] ?? 0)) & 255, array(5, 6), true);
}
