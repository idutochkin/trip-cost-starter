$(function () {
    var $split = $('#trip-split');
    var $status = $split.find('.request-status');
    $.getJSON('api/trip_split.php', { trip_id: $split.data('trip-id') })
        .done(function (data) {
            var $body = $split.find('tbody');
            var estimatedClients = new Set();
            var total = 0n;

            // Справочное значение показываем рядом с исходным замером конкретного груза.
            $.each(data.notices, function (_, notice) {
                var $cell = $('#trip-cargo [data-cargo-volume="' + notice.cargo_id + '"]');
                if (notice.type === 'estimated') {
                    estimatedClients.add(notice.client_id);
                    $('<span>').addClass('volume-reference')
                        .attr('title', 'Исторических замеров: ' + notice.samples)
                        .text('≈ ' + volumeText(notice.volume_m3, 3) + ' по истории')
                        .appendTo($cell);
                } else {
                    $('<span>').addClass('volume-reference')
                        .text('Сверить · по другим рейсам ≈ ' + volumeText(notice.expected_m3, 3))
                        .appendTo($cell);
                }
            });

            $.each(data.clients, function (_, client) {
                var $row = $('<tr>').appendTo($body);
                $('<td>').text(client.name).appendTo($row);
                $('<td>').addClass('r').text(client.cargo_count).appendTo($row);
                $('<td>').addClass('r').text(num(client.weight_kg)).appendTo($row);
                var $volume = $('<td>').addClass('r').text(volumeText(client.volume_m3)).appendTo($row);
                if (estimatedClients.has(client.client_id)) {
                    $('<span>').addClass('volume-reference').text('Включает оценку').appendTo($volume);
                }
                $('<td>').addClass('r').text(num(client.share * 100)).appendTo($row);
                $('<td>').addClass('r').text(money(client.amount)).appendTo($row);
                total += BigInt(client.amount.replace('.', ''));
            });
            if (!data.clients.length) {
                $('<tr>').append($('<td>').attr('colspan', 6).addClass('empty').text('Грузов нет')).appendTo($body);
            }
            var digits = total.toString().padStart(3, '0');
            $split.find('.split-total').text(money(digits.slice(0, -2) + '.' + digits.slice(-2)));
            $split.find('.split-cost').text(money(data.cost));
            $status.prop('hidden', true);
            $split.find('table').prop('hidden', false);
        })
        .fail(function (xhr) {
            $status.addClass('request-error').text(apiError(xhr));
        });
});
