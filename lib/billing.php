<?php

/**
 * Доли клиентов в стоимости рейса.
 *
 * Стоимость рейса делится между клиентами пропорционально весу их груза.
 * Возвращает [client_id => [name, weight_kg, share, amount]], share: доля от 0 до 1.
 */
function calc_share($trip_id)
{
    $trip_id = (int)$trip_id;
    $trip = db()->query("SELECT cost FROM trips WHERE id = $trip_id")->fetch();
    $rows = db()->query("SELECT c.client_id, cl.name, SUM(c.weight_kg) AS weight_kg
        FROM cargo c
        JOIN clients cl ON cl.id = c.client_id
        WHERE c.trip_id = $trip_id
        GROUP BY c.client_id, cl.name")->fetchAll();

    $total_weight = 0;
    foreach ($rows as $row) {
        $total_weight += $row['weight_kg'];
    }

    $result = array();
    foreach ($rows as $row) {
        $share = $total_weight > 0 ? $row['weight_kg'] / $total_weight : 0;
        $result[$row['client_id']] = array(
            'name' => $row['name'],
            'weight_kg' => $row['weight_kg'],
            'share' => $share,
            'amount' => round($trip['cost'] * $share, 2),
        );
    }

    return $result;
}

/**
 * Проверяет, что после записи сумма совпадёт при чтении и при форматировании для CSV.
 */
function check_billing_amount(PDOStatement $as_real, int $cents, string $context): void
{
    $decimal = cents_string($cents);
    $as_real->execute(array($decimal));
    $rubles = $as_real->fetchColumn();
    if (scaled_units($rubles, 100, $context) !== $cents || number_format($rubles, 2, '.', '') !== $decimal) {
        throw new DomainException("$context. Сумму нельзя сохранить с точностью до копейки.", 422);
    }
}

/**
 * Сравнивает сохранённые счета с начислениями по рейсам выбранного месяца.
 * Один и тот же расчёт используется для предпросмотра и записи.
 */
function billing_plan(PDO $db, string $period): array
{
    $history = volume_history($db);
    $trips = $db->prepare("SELECT * FROM trips WHERE departure_date LIKE ? AND status <> 'cancelled'
        ORDER BY departure_date, id");
    $trips->execute(array($period . '%'));

    $charges = array();
    $splits = array();
    $notices = array();
    foreach ($trips as $trip) {
        $split = calculate_trip_split($db, $trip, $history);
        foreach ($split['clients'] as $id => $client) {
            $charges[$id][$trip['id']] = $client['amount_cents'];
        }
        $splits[$trip['id']] = $split;
        array_push($notices, ...$split['notices']);
    }

    $query = $db->prepare("SELECT * FROM invoices WHERE period = ? ORDER BY client_id, id");
    $query->execute(array($period));
    $invoices = array();
    foreach ($query as $invoice) {
        $id = $invoice['client_id'];
        if (isset($invoices[$id])) {
            throw new DomainException("У клиента № $id несколько счетов за $period. Требуется сверка.", 422);
        }
        $invoices[$id] = $invoice;
    }

    $lines_query = $db->prepare("SELECT id, trip_id, amount FROM invoice_lines WHERE invoice_id = ? ORDER BY trip_id, id");
    $as_real = $db->prepare("SELECT CAST(? AS REAL)");
    $entries = array();
    $before_state = array();
    $after_state = array();
    $total_before = 0;
    $total_after = 0;
    foreach (get_clients() as $client) {
        $id = $client['id'];
        $invoice = $invoices[$id] ?? null;
        $amounts = $charges[$id] ?? array();
        if (!$invoice && !$amounts) {
            continue;
        }
        $saved = array();
        $lines = array();
        if ($invoice) {
            $lines_query->execute(array($invoice['id']));
            $lines = $lines_query->fetchAll();
            foreach ($lines as $line) {
                $saved[$line['trip_id']] = scaled_units($line['amount'], 100, "Счёт № {$invoice['id']}");
            }
        }
        $context = "Клиент № $id";
        $before = scaled_units($invoice['total'] ?? 0, 100, $context);
        $after = $before;
        // Счёт сохраняет исходные строки и сумму, если у клиента нет подходящих рейсов.
        $operation = 'skipped';
        if ($amounts) {
            $after = 0;
            foreach ($amounts as $amount) {
                $after = add_units($after, $amount, $context);
            }
            // Для сравнения состав строк сортируется по ключу. Запись сохраняет порядок отправления для CSV.
            $by_trip = $amounts;
            ksort($by_trip, SORT_NUMERIC);
            $matched = $saved === $by_trip && count($lines) === count($saved) && $before === $after;
            $operation = !$invoice ? 'create' : ($matched ? 'unchanged' : 'update');
            if (!$matched) {
                check_billing_amount($as_real, $after, $context);
                foreach ($amounts as $trip_id => $amount) {
                    check_billing_amount($as_real, $amount, "$context, рейс № $trip_id");
                }
            }
        }
        $status = $invoice['status'] ?? 'draft';
        $sent_at = $invoice['sent_at'] ?? null;
        $exported_at = $invoice['exported_at'] ?? null;
        $entries[$id] = array(
            'client_id' => $id, 'name' => $client['name'], 'invoice_id' => $invoice['id'] ?? null,
            'before' => cents_string($before), 'after' => cents_string($after),
            'diff' => cents_string(add_units($after, -$before, $context)),
            'operation' => $operation, 'status' => $status, 'sent_at' => $sent_at, 'exported_at' => $exported_at,
            'amounts' => $amounts,
        );
        $before_state[$id] = array($invoice, $lines);
        $after_state[$id] = array($after, $amounts ?: $saved, $status, $sent_at, $exported_at);
        $total_before = add_units($total_before, $before, "Счета за $period");
        $total_after = add_units($total_after, $after, "Счета за $period");
    }
    ksort($before_state, SORT_NUMERIC);
    ksort($after_state, SORT_NUMERIC);
    ksort($splits, SORT_NUMERIC);
    // Первый хеш описывает сохранённые счета, второй — начисления и отметки для сверки.
    return array(
        'period' => $period, 'entries' => $entries, 'notices' => $notices,
        'total_before' => cents_string($total_before), 'total_after' => cents_string($total_after),
        'preview_version' => hash('sha256', serialize(array($period, $before_state)))
            . '.' . hash('sha256', serialize(array($period, $splits, $after_state))),
    );
}

/**
 * Возвращает предпросмотр по согласованному снимку SQLite без записи.
 */
function billing_preview(PDO $db, string $period): array
{
    return sqlite_transaction($db, function () use ($db, $period) {
        $plan = billing_plan($db, $period);
        $plan['clients'] = array();
        foreach ($plan['entries'] as $entry) {
            unset($entry['amounts']);
            $plan['clients'][] = $entry;
        }
        unset($plan['entries']);
        return $plan;
    });
}

/**
 * Записывает все изменения за месяц одной транзакцией.
 *
 * Версия проверяется под блокировкой. Если другой запрос уже записал тот же
 * результат, повтор возвращает ноль изменений.
 */
function billing_apply(PDO $db, string $period, ?string $preview_version): array
{
    return sqlite_transaction($db, function () use ($db, $period, $preview_version) {
        $plan = billing_plan($db, $period);
        $pending = array_filter($plan['entries'], static fn($entry) => in_array($entry['operation'], array('create', 'update'), true));
        if ($preview_version !== null && $preview_version !== $plan['preview_version']) {
            $same_target = substr($preview_version, 65) === substr($plan['preview_version'], 65);
            if (!$same_target || $pending) {
                throw new DomainException('Данные изменились. Покажите новый предпросмотр и подтвердите расчёт ещё раз.', 409);
            }
        }

        $result = array(
            'period' => $period, 'created' => 0, 'updated' => 0, 'changes' => array(), 'review' => array(),
            'total_before' => $plan['total_before'], 'total_after' => $plan['total_after'],
        );
        $create = $db->prepare("INSERT INTO invoices (client_id, period, status, total, created_at)
            VALUES (?, ?, 'draft', CAST(? AS REAL), datetime('now', 'localtime'))");
        $update = $db->prepare("UPDATE invoices SET total = CAST(? AS REAL) WHERE id = ?");
        $remove = $db->prepare("DELETE FROM invoice_lines WHERE invoice_id = ?");
        $insert = $db->prepare("INSERT INTO invoice_lines (invoice_id, trip_id, amount) VALUES (?, ?, CAST(? AS REAL))");

        foreach ($pending as $entry) {
            if ($entry['operation'] === 'create') {
                $create->execute(array($entry['client_id'], $period, $entry['after']));
                $entry['invoice_id'] = (int)$db->lastInsertId();
                $result['created']++;
            } else {
                $update->execute(array($entry['after'], $entry['invoice_id']));
                $remove->execute(array($entry['invoice_id']));
                $result['updated']++;
            }
            foreach ($entry['amounts'] as $trip_id => $amount) {
                $insert->execute(array($entry['invoice_id'], $trip_id, cents_string($amount)));
            }
            unset($entry['amounts']);
            $result['changes'][] = $entry;
            if ($entry['status'] === 'sent' || $entry['sent_at'] !== null || $entry['exported_at'] !== null) {
                $result['review'][] = $entry;
            }
        }
        return $result;
    }, true);
}
