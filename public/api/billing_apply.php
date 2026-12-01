<?php
require __DIR__ . '/../../lib/bootstrap.php';

billing_api('POST', function () {
    $period = $_POST['period'] ?? null;
    $version = $_POST['preview_version'] ?? null;
    if (!billing_period_valid($period)) {
        throw new DomainException('Укажите календарный месяц в формате ГГГГ-ММ.', 400);
    }
    if ($version !== null && (!is_string($version) || !preg_match('/\A[a-f0-9]{64}\.[a-f0-9]{64}\z/', $version))) {
        throw new DomainException('Некорректная версия предпросмотра.', 400);
    }
    return billing_apply(db(), $period, $version);
});
