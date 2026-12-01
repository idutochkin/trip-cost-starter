<?php
require __DIR__ . '/../../lib/bootstrap.php';

billing_api('GET', function () {
    $raw_id = $_GET['trip_id'] ?? null;
    $limit = (string)PHP_INT_MAX;
    $digits = is_string($raw_id) ? ltrim($raw_id, '0') : '';
    if (!preg_match('/\A[1-9][0-9]*\z/', $digits)
        || strlen($digits) > strlen($limit)
        || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
        throw new DomainException('Укажите положительный идентификатор рейса.', 400);
    }
    $id = (int)$digits;

    $db = db();
    return sqlite_transaction($db, function () use ($db, $id) {
        $query = $db->prepare("SELECT * FROM trips WHERE id = ?");
        $query->execute(array($id));
        $trip = $query->fetch();
        if (!$trip) {
            throw new DomainException('Рейс не найден.', 404);
        }
        $split = calculate_trip_split($db, $trip, volume_history($db));
        $clients = array();
        foreach ($split['clients'] as $client) {
            $client['volume_m3'] = $client['volume_units'] / 1_000_000;
            $client['amount'] = cents_string($client['amount_cents']);
            unset($client['volume_units'], $client['amount_cents']);
            $clients[] = $client;
        }
        return array(
            'trip_id' => $id, 'number' => $trip['number'], 'cost' => cents_string($split['cost_cents']),
            'clients' => $clients, 'notices' => $split['notices'],
        );
    });
});
