$(function () {
    var $container = $('#trip-split');
    var $loading = $('#trip-split-loading');
    var $error = $('#trip-split-error');
    var $table = $('#trip-split-table');
    var $tbody = $table.find('tbody');
    var method_labels = {
        volume: 'по объёму',
        weight: 'по весу',
        equal: 'в равных долях'
    };

    $.getJSON('api/trip_split.php', {
        trip_id: $container.data('trip-id')
    })
        .done(function (data) {
            $tbody.empty();
            $('#trip-split-title').text(
                'Распределение стоимости (' +
                (method_labels[data.basis] || 'в равных долях') + ')'
            );

            $.each(data.clients, function (i, client) {
                $tbody.append(
                    '<tr>' +
                    '<td>' + esc(client.name) + '</td>' +
                    '<td class="r">' + num(client.weight_kg) + '</td>' +
                    '<td class="r">' + num(client.volume_m3) + '</td>' +
                    '<td class="r">' + num(client.share * 100) + '</td>' +
                    '<td class="r">' + money(client.amount) + '</td>' +
                    '</tr>'
                );
            });

            $tbody.append(
                '<tr class="total">' +
                '<td colspan="4">Итого</td>' +
                '<td class="r">' + money(data.cost) + '</td>' +
                '</tr>'
            );
            $table.prop('hidden', false);
        })
        .fail(function (xhr) {
            var message = xhr.responseJSON && xhr.responseJSON.error
                ? xhr.responseJSON.error
                : 'Не удалось загрузить распределение стоимости.';
            $error.text(message).prop('hidden', false);
        })
        .always(function () {
            $loading.prop('hidden', true);
        });
});
