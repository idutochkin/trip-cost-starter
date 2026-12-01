<?php
// Формат файла согласован с бухгалтерией. Его разбирает обработка загрузки счетов в 1С.
require __DIR__ . '/../lib/bootstrap.php';

$db = db();
// Подготовим CSV и отметим счета в одной транзакции, прежде чем отдавать файл.
$out = fopen('php://temp', 'w+b');
if ($out === false) {
    http_response_code(500);
    exit('Не удалось подготовить файл выгрузки.');
}

try {
    sqlite_transaction($db, function () use ($db, $out) {
        $invoices = $db->query("SELECT i.*, cl.name AS client_name, cl.inn
            FROM invoices i JOIN clients cl ON cl.id = i.client_id
            WHERE i.status = 'sent' AND i.exported_at IS NULL
            ORDER BY i.id")->fetchAll();
        if (fwrite($out, "\xEF\xBB\xBF") !== 3
            || fputcsv($out, array('invoice', 'inn', 'client', 'period', 'trip', 'amount'), ';', '"', '') === false) {
            throw new RuntimeException('Ошибка записи заголовка CSV.');
        }

        $lines = $db->prepare("SELECT l.amount, t.number
            FROM invoice_lines l JOIN trips t ON t.id = l.trip_id
            WHERE l.invoice_id = ? ORDER BY l.id");
        $mark = $db->prepare("UPDATE invoices SET exported_at = datetime('now', 'localtime') WHERE id = ?");
        foreach ($invoices as $invoice) {
            $lines->execute(array($invoice['id']));
            foreach ($lines as $line) {
                $row = array(
                    $invoice['id'], $invoice['inn'], $invoice['client_name'], $invoice['period'],
                    $line['number'], number_format($line['amount'], 2, ',', ''),
                );
                if (fputcsv($out, $row, ';', '"', '') === false) {
                    throw new RuntimeException('Ошибка записи строки CSV.');
                }
            }
            $mark->execute(array($invoice['id']));
        }
        if (!rewind($out)) {
            throw new RuntimeException('Ошибка чтения подготовленного CSV.');
        }
    }, true);
} catch (Throwable $error) {
    fclose($out);
    if (sqlite_busy($error)) {
        http_response_code(503);
        header('Retry-After: 2');
        exit('База занята. Повторите выгрузку чуть позже.');
    }
    error_log($error->getMessage());
    http_response_code(500);
    exit('Не удалось подготовить файл выгрузки.');
}

header('Cache-Control: no-store');
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="invoices_' . date('Ymd_His') . '.csv"');
fpassthru($out);
fclose($out);
