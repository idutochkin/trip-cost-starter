<?php
require __DIR__ . '/../lib/db.php';

$db = db();
try {
    sqlite_transaction($db, function () use ($db) {
        $conflicts = $db->query("SELECT 'invoices' AS table_name, client_id AS first_key, period AS second_key
                FROM invoices GROUP BY client_id, period HAVING COUNT(*) > 1
            UNION ALL
            SELECT 'invoice_lines', invoice_id, trip_id
                FROM invoice_lines GROUP BY invoice_id, trip_id HAVING COUNT(*) > 1")->fetchAll();
        if ($conflicts) {
            $keys = array_map(static fn($r) => "{$r['table_name']} ({$r['first_key']}, {$r['second_key']})", $conflicts);
            throw new RuntimeException('Нужна сверка дубликатов: ' . implode(', ', $keys));
        }
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS invoices_client_period ON invoices(client_id, period)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS invoice_lines_invoice_trip ON invoice_lines(invoice_id, trip_id)');
    }, true);
    echo "Миграция счетов применена.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
