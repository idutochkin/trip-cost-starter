<?php

/**
 * Переводит значение из SQLite REAL в целые копейки или миллионные доли м³.
 * Проверка диапазона предшествует приведению к int.
 */
function scaled_units(float $value, int $scale, string $context): int
{
    $units = round($value * $scale, 0, PHP_ROUND_HALF_UP);
    if (!is_finite($units) || abs($units) >= (float)PHP_INT_MAX) {
        throw new DomainException("$context. Значение вне диапазона расчёта.", 422);
    }
    return (int)$units;
}

function add_units(int $a, int $b, string $context): int
{
    $sum = $a + $b;
    if (!is_int($sum)) {
        throw new DomainException("$context. Итог вне диапазона расчёта.", 422);
    }
    return $sum;
}

function cents_string(int $cents): string
{
    return ($cents < 0 ? '-' : '') . abs(intdiv($cents, 100))
        . '.' . str_pad((string)abs($cents % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Группирует положительные замеры по клиенту и описанию груза.
 * Дата и рейс хранятся для отбора наблюдений при оценке и сверке.
 */
function volume_history(PDO $db): array
{
    $history = array();
    $rows = $db->query("SELECT c.trip_id, t.departure_date, c.client_id, c.description,
            c.volume_m3 / c.weight_kg AS ratio
        FROM cargo c JOIN trips t ON t.id = c.trip_id
        WHERE c.volume_m3 > 0 AND c.weight_kg > 0
        ORDER BY t.departure_date, c.id");
    foreach ($rows as $row) {
        $history[$row['client_id']][$row['description']][] = $row;
    }
    return $history;
}

function median_ratio(array $measurements): float
{
    $ratios = array_column($measurements, 'ratio');
    sort($ratios, SORT_NUMERIC);
    $middle = intdiv(count($ratios), 2);
    return ($ratios[$middle] + $ratios[intdiv(count($ratios) - 1, 2)]) / 2;
}

/**
 * Возвращает объём груза для расчёта в миллионных долях м³.
 *
 * Пропуски и нули оцениваются по более ранним замерам. Положительный замер
 * участвует в расчёте как записан. Отклонение добавляется в список для сверки.
 */
function effective_volume(array $cargo, array $trip, array $history, array &$notices): int
{
    $context = "Рейс {$trip['number']}, груз № {$cargo['id']}";
    $volume = (float)$cargo['volume_m3'];
    $weight = (float)$cargo['weight_kg'];
    $measurements = $history[$cargo['client_id']][$cargo['description']] ?? array();
    $notice = array(
        'trip_id' => $trip['id'], 'trip_number' => $trip['number'],
        'cargo_id' => $cargo['id'], 'client_id' => $cargo['client_id'],
        'description' => $cargo['description'],
    );

    if ($volume < 0 || !is_finite($volume)) {
        throw new DomainException("$context. Некорректный объём.", 422);
    }
    if ($volume === 0.0) {
        $earlier = array_filter($measurements, static fn($m) => $m['departure_date'] < $trip['departure_date']);
        if ($weight <= 0 || !$earlier) {
            $reason = $weight <= 0 ? 'Для оценки нужен положительный вес.' : 'Нет более ранних замеров объёма.';
            throw new DomainException("$context. $reason", 422);
        }
        $volume = $weight * median_ratio($earlier);
        $units = scaled_units($volume, 1_000_000, $context);
        $notices[] = $notice + array('type' => 'estimated', 'volume_m3' => $units / 1_000_000, 'samples' => count($earlier));
        return $units;
    }

    $others = array_filter($measurements, static fn($m) => $m['trip_id'] !== $trip['id']);
    if ($weight > 0 && count(array_unique(array_column($others, 'trip_id'))) >= 2) {
        $expected = $weight * median_ratio($others);
        if ($expected > 0 && abs($volume - $expected) / $expected > 0.20) {
            $notices[] = $notice + array('type' => 'outlier', 'volume_m3' => $volume, 'expected_m3' => $expected);
        }
    }
    return scaled_units($volume, 1_000_000, $context);
}

/**
 * Распределяет стоимость рейса пропорционально объёму грузов клиентов.
 *
 * Целые части квот вычисляются в копейках. Остаток распределяется по дробной
 * части квоты, при равенстве приоритет у клиента с большим идентификатором.
 */
function calculate_trip_split(PDO $db, array $trip, array $history): array
{
    $context = "Рейс {$trip['number']}";
    if ((float)$trip['cost'] < 0) {
        throw new DomainException("$context. Стоимость рейса отрицательная.", 422);
    }
    $cost = scaled_units($trip['cost'], 100, $context);
    $query = $db->prepare("SELECT c.*, cl.name FROM cargo c JOIN clients cl ON cl.id = c.client_id
        WHERE c.trip_id = ? ORDER BY c.id");
    $query->execute(array($trip['id']));
    $clients = array();
    $notices = array();
    $volume = 0;
    foreach ($query as $cargo) {
        $id = $cargo['client_id'];
        $clients[$id] ??= array(
            'client_id' => $id, 'name' => $cargo['name'],
            'cargo_count' => 0, 'weight_kg' => 0, 'volume_units' => 0,
        );
        $units = effective_volume($cargo, $trip, $history, $notices);
        $clients[$id]['cargo_count']++;
        $clients[$id]['weight_kg'] += $cargo['weight_kg'];
        $clients[$id]['volume_units'] = add_units($clients[$id]['volume_units'], $units, $context);
        $volume = add_units($volume, $units, $context);
    }
    if ($volume === 0 && ($cost > 0 || $clients)) {
        throw new DomainException("$context. Нет положительного объёма для распределения.", 422);
    }

    $remainders = array();
    $left = $cost;
    ksort($clients, SORT_NUMERIC);
    foreach ($clients as $id => &$client) {
        $units = $client['volume_units'];
        if ($units > intdiv(PHP_INT_MAX, max(1, $cost))) {
            throw new DomainException("$context. Значения вне диапазона расчёта долей.", 422);
        }
        $quota = $cost * $units;
        $client['amount_cents'] = intdiv($quota, $volume);
        $client['share'] = $units / $volume;
        $remainders[$id] = $quota % $volume;
        $left -= $client['amount_cents'];
    }
    unset($client);
    $order = array_keys($remainders);
    usort($order, static fn($a, $b) => ($remainders[$b] <=> $remainders[$a]) ?: ($b <=> $a));
    foreach (array_slice($order, 0, $left) as $id) {
        $clients[$id]['amount_cents']++;
    }
    return array('cost_cents' => $cost, 'clients' => $clients, 'notices' => $notices);
}
