<?php
require __DIR__ . '/../../lib/bootstrap.php';

billing_api('GET', function () {
    $period = $_GET['period'] ?? null;
    if (!billing_period_valid($period)) {
        throw new DomainException('Укажите календарный месяц в формате ГГГГ-ММ.', 400);
    }
    return billing_preview(db(), $period);
});
