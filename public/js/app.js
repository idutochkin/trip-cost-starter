function esc(s) {
    return $('<div>').text(s === null || s === undefined ? '' : String(s)).html();
}

function money(x) {
    if (typeof x === 'string' && /^-?\d+\.\d{2}$/.test(x)) {
        var parts = x.split('.');
        return parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0') + ',' + parts[1];
    }
    return Number(x).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function num(x) {
    return Number(x).toLocaleString('ru-RU', { maximumFractionDigits: 1 });
}

function volumeText(x, digits = 6) {
    var value = Number(x);
    if (value > 0 && value < 10 ** -digits) {
        digits = 6;
    }
    return value.toLocaleString('ru-RU', { maximumFractionDigits: digits });
}

// Показывает, какие объёмы оценены по истории и какие замеры требуют сверки.
function renderVolumeNotices($list, notices) {
    $list.empty().prop('hidden', notices.length === 0);
    $.each(notices, function (_, notice) {
        var label = 'Рейс ' + notice.trip_number + ', груз № ' + notice.cargo_id;
        if (notice.description) {
            label += ' (' + notice.description + ')';
        }
        var message = notice.type === 'estimated'
            ? 'объём оценён в ' + volumeText(notice.volume_m3) + ' м³. Исторических замеров: ' + notice.samples + '.'
            : 'сверьте объём ' + volumeText(notice.volume_m3) + ' м³. Оценка по другим рейсам: ' + volumeText(notice.expected_m3) + ' м³.';
        $('<li>').text(label + ' — ' + message).appendTo($list);
    });
}

function apiError(xhr) {
    return xhr.responseJSON && xhr.responseJSON.error || 'Не удалось получить данные. Повторите запрос.';
}
