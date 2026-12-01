<?php
require __DIR__ . '/../lib/bootstrap.php';

$period = $_POST['period'] ?? $_GET['period'] ?? null;
$query = billing_period_valid($period) ? '?' . http_build_query(array('period' => $period)) : '';
header('Location: billing.php' . $query, true, 303);
