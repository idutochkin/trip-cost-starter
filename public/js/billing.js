$(function () {
    var $form = $('#billing-preview');
    var $period = $('#billing-period');
    var $show = $form.find('[type=submit]');
    var $apply = $('#billing-apply');
    var $status = $('#billing-status');
    var $report = $('#billing-report');
    var $title = $('#billing-report-title');
    var $table = $('#billing-table');
    var $actions = $('#billing-actions');
    var $notices = $('#billing-notices');
    var $details = $('#billing-notice-details');
    var $review = $('#billing-review');
    var dialog = $('#billing-confirm')[0];
    var pending = null;
    // Номер запроса позволяет игнорировать запоздалые ответы после смены месяца.
    var sequence = 0;

    function status(message, tone) {
        $status.text(message || '').toggleClass('msg', tone === 'success')
            .attr('role', tone === 'error' ? 'alert' : 'status').prop('hidden', !message);
    }

    function busy(active) {
        $show.prop('disabled', active);
        $apply.prop('disabled', active || pending === null);
        $form.attr('aria-busy', String(active));
    }

    function monthLabel(period) {
        return new Date(period + '-01T00:00:00Z').toLocaleDateString('ru-RU', {
            month: 'long', year: 'numeric', timeZone: 'UTC'
        });
    }

    function countsLabel(counts) {
        return 'Новые счета: ' + counts.created + ' · Обновляемые: ' + counts.updated;
    }

    function signedMoney(amount) {
        return amount.charAt(0) !== '-' && amount !== '0.00' ? '+' + money(amount) : money(amount);
    }

    function difference(before, after) {
        // API передаёт суммы строками. Разница итогов считается в целых копейках.
        var cents = BigInt(after.replace('.', '')) - BigInt(before.replace('.', ''));
        var negative = cents < 0n;
        var digits = (negative ? -cents : cents).toString().padStart(3, '0');
        return (negative ? '-' : '') + digits.slice(0, -2) + '.' + digits.slice(-2);
    }

    function needsReview(client) {
        return client.status === 'sent' || client.sent_at !== null || client.exported_at !== null;
    }

    function render(data, clients, title) {
        var $body = $table.find('tbody').empty();
        var descriptions = {
            create: 'Новый счёт',
            update: 'Изменение начислений',
            unchanged: 'Без изменений',
            skipped: 'Нет подходящих рейсов'
        };
        $.each(clients, function (_, client) {
            var $row = $('<tr>').appendTo($body);
            $('<td>').text(client.name).appendTo($row);
            var $invoice = $('<td>').appendTo($row);
            if (client.invoice_id !== null) {
                $('<a>').attr('href', 'invoice.php?id=' + client.invoice_id)
                    .text('№ ' + client.invoice_id).appendTo($invoice);
            } else {
                $invoice.text('Новый');
            }
            $('<td>').addClass('r').text(money(client.before)).appendTo($row);
            $('<td>').addClass('r').text(money(client.after)).appendTo($row);
            $('<td>').addClass('r').text(signedMoney(client.diff)).appendTo($row);
            var $change = $('<td>').appendTo($row);
            $('<span>').text(descriptions[client.operation]).appendTo($change);
            if (client.operation === 'update' && needsReview(client)) {
                $change.append('<br>');
                $('<small>')
                    .text(client.exported_at !== null ? 'Уже выгружен в 1С' : 'Отправлен клиенту')
                    .appendTo($change);
            }
        });
        if (!clients.length) {
            $('<tr>').append($('<td>').attr('colspan', 6).addClass('empty')
                .text('Счетов для отображения нет')).appendTo($body);
        }
        $title.text(title + ' · ' + monthLabel(data.period));
        $('#billing-total-before').text(money(data.total_before) + ' ₽');
        $('#billing-total-after').text(money(data.total_after) + ' ₽');
        $('#billing-total-diff').text(signedMoney(difference(data.total_before, data.total_after)) + ' ₽');
        $report.prop('hidden', false);
    }

    function renderNotices(notices) {
        var estimates = notices.filter(function (n) { return n.type === 'estimated'; }).length;
        var parts = [];
        if (estimates) parts.push('Оценка объёма: ' + estimates);
        if (notices.length > estimates) parts.push('Замеры для сверки: ' + (notices.length - estimates));
        $details.find('summary').text(parts.join(' · '));
        renderVolumeNotices($notices, notices);
        $details.prop('hidden', notices.length === 0).prop('open', false);
    }

    function renderReview(invoices) {
        var $list = $review.find('ul').empty();
        $.each(invoices, function (_, invoice) {
            var $item = $('<li>').appendTo($list);
            $('<a>').attr('href', 'invoice.php?id=' + invoice.invoice_id)
                .text('Счёт № ' + invoice.invoice_id).appendTo($item);
            var note = invoice.exported_at !== null
                ? 'уже выгружен в 1С. Сверьте сумму с 1С и экземпляром клиента.'
                : 'отправлен клиенту. Сверьте сумму с его экземпляром до выгрузки в 1С.';
            $item.append(document.createTextNode(', ' + invoice.name + ' — ' + note));
        });
        $review.prop('hidden', invoices.length === 0);
    }

    $period.on('input change', function () {
        sequence++;
        pending = null;
        busy(false);
        $report.prop('hidden', true);
        status('');
        var period = $period.val();
        $('#billing-register').attr('href', 'invoices.php' + (period ? '?period=' + encodeURIComponent(period) : ''));
    });

    $form.on('submit', function (event) {
        event.preventDefault();
        var request = ++sequence;
        pending = null;
        busy(true);
        $report.prop('hidden', true);
        status('Загрузка предпросмотра…');
        $.getJSON('api/billing_preview.php', { period: $period.val() })
            .done(function (data) {
                if (request !== sequence) return;
                renderReview([]);
                render(data, data.clients, 'Предпросмотр');
                renderNotices(data.notices);
                var counts = { created: 0, updated: 0, review: 0 };
                data.clients.forEach(function (client) {
                    if (client.operation === 'create') counts.created++;
                    if (client.operation === 'update') {
                        counts.updated++;
                        if (needsReview(client)) counts.review++;
                    }
                });
                if (counts.created || counts.updated) {
                    pending = { period: data.period, version: data.preview_version, counts: counts };
                }
                $('#billing-action-counts').text(countsLabel(counts));
                $('#billing-action-note').text(counts.review
                    ? 'Счетов, требующих сверки после применения: ' + counts.review + '.'
                    : 'Изменения запишутся после подтверждения.');
                $actions.prop('hidden', pending === null);
                status(pending ? '' : 'Изменений к применению нет.');
                $title.trigger('focus');
            })
            .fail(function (xhr) {
                if (request === sequence) status(apiError(xhr), 'error');
            })
            .always(function () {
                if (request === sequence) busy(false);
            });
    });

    $apply.on('click', function () {
        if (!pending) return;
        $('#billing-confirm-period').text('Месяц отправления: ' + monthLabel(pending.period));
        $('#billing-confirm-counts').text(countsLabel(pending.counts));
        $('#billing-confirm-note').text('После пересчёта сверьте отправленные и выгруженные счета с бухгалтерией.')
            .prop('hidden', pending.counts.review === 0);
        dialog.returnValue = '';
        dialog.showModal();
    });

    $(dialog).on('close', function () {
        if (dialog.returnValue !== 'apply' || !pending) return;
        var request = ++sequence;
        var confirmed = pending;
        pending = null;
        $period.prop('disabled', true);
        busy(true);
        status('Применение расчёта…');
        $.post('api/billing_apply.php', { period: confirmed.period, preview_version: confirmed.version }, null, 'json')
            .done(function (data) {
                if (request !== sequence) return;
                $actions.prop('hidden', true);
                render(data, data.changes, 'Результат пересчёта');
                renderReview(data.review);
                status('Готово. Создано ' + data.created + ', обновлено ' + data.updated + '.', 'success');
                $title.trigger('focus');
            })
            .fail(function (xhr) {
                if (request !== sequence) return;
                if (xhr.status === 503 || xhr.status === 0) {
                    pending = confirmed;
                }
                $actions.prop('hidden', pending === null);
                status(apiError(xhr), 'error');
            })
            .always(function () {
                $period.prop('disabled', false);
                if (request === sequence) busy(false);
            });
    });
});
