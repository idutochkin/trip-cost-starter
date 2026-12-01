<?php
require __DIR__ . '/../lib/bootstrap.php';

$period = $_GET['period'] ?? null;
if (!billing_period_valid($period)) {
    $period = db()->query("SELECT substr(MAX(departure_date), 1, 7) FROM trips")->fetchColumn() ?: date('Y-m');
}

page_header('Счета за месяц');
?>
<main>
    <h1>Счета за месяц</h1>
    <form id="billing-preview" class="actions">
        <label for="billing-period">Месяц отправления:</label>
        <input id="billing-period" type="month" name="period" value="<?= h($period) ?>" required>
        <button type="submit">Показать</button>
        <a id="billing-register" href="invoices.php?period=<?= h(rawurlencode($period)) ?>">Реестр счетов</a>
    </form>

    <p id="billing-status" role="status" hidden></p>

    <section id="billing-report" aria-labelledby="billing-report-title" hidden>
        <h2 id="billing-report-title" tabindex="-1"></h2>
        <p id="billing-totals">
            Было <span id="billing-total-before"></span> ·
            Стало <strong id="billing-total-after"></strong> ·
            Разница <span id="billing-total-diff"></span>
        </p>
        <div id="billing-actions" class="actions" hidden>
            <strong id="billing-action-counts"></strong>
            <button id="billing-apply" type="button" disabled>Применить</button>
            <p id="billing-action-note"></p>
        </div>

        <section id="billing-review" role="alert" hidden>
            <strong>Требуется сверка с бухгалтерией</strong>
            <p>Пересчёт изменил начисления по ранее отправленным или выгруженным счетам.</p>
            <ul></ul>
        </section>

        <table id="billing-table" class="grid">
            <thead>
            <tr>
                <th scope="col">Клиент</th>
                <th scope="col">Счёт</th>
                <th scope="col" class="r">Было, ₽</th>
                <th scope="col" class="r">Стало, ₽</th>
                <th scope="col" class="r">Разница, ₽</th>
                <th scope="col">Изменение</th>
            </tr>
            </thead>
            <tbody></tbody>
        </table>
        <details id="billing-notice-details" hidden>
            <summary></summary>
            <ul id="billing-notices"></ul>
        </details>
    </section>
</main>

<dialog id="billing-confirm" aria-labelledby="billing-confirm-title">
    <form method="dialog">
        <h2 id="billing-confirm-title">Подтвердите пересчёт</h2>
        <p id="billing-confirm-period"></p>
        <p id="billing-confirm-counts"></p>
        <p id="billing-confirm-note" hidden></p>
        <div class="actions">
            <button type="submit" value="cancel" autofocus>Отмена</button>
            <button type="submit" value="apply">Подтвердить</button>
        </div>
    </form>
</dialog>
<script src="js/billing.js"></script>
<?php page_footer();
