$(function () {
    var $filter = $('#billing-filter');
    var $period = $filter.find('[name="period"]');
    var $message = $('#billing-message');
    var $loading = $('#billing-loading');
    var $table = $('#billing-preview');
    var $tbody = $table.find('tbody');
    var $apply = $('#billing-apply');
    var busy = false;
    var canApply = false;

    function showMessage(message, isError) {
        $message
            .text(message)
            .toggleClass('error', Boolean(isError))
            .prop('hidden', false);
    }

    function showError(xhr) {
        var message = xhr.responseJSON && xhr.responseJSON.error
            ? xhr.responseJSON.error
            : 'Не удалось выполнить запрос. Попробуйте ещё раз.';
        showMessage(message, true);
    }

    function renderPreview(data) {
        $tbody.empty();

        if (!data.clients.length) {
            $tbody.append(
                '<tr><td colspan="5" class="empty">Счетов за этот месяц нет</td></tr>'
            );
        } else {
            $.each(data.clients, function (i, client) {
                var invoice = client.invoice_id
                    ? '<a href="invoice.php?id=' + Number(client.invoice_id) +
                        '">№ ' + Number(client.invoice_id) + '</a>'
                    : '—';
                var difference = Number(client.diff) > 0
                    ? '+' + money(client.diff)
                    : money(client.diff);

                $tbody.append(
                    '<tr>' +
                    '<td>' + esc(client.name) + '</td>' +
                    '<td>' + invoice + '</td>' +
                    '<td class="r">' + money(client.before) + '</td>' +
                    '<td class="r">' + money(client.after) + '</td>' +
                    '<td class="r">' + difference + '</td>' +
                    '</tr>'
                );
            });
        }

        $tbody.append(
            '<tr class="total">' +
            '<td colspan="2">Итого</td>' +
            '<td class="r">' + money(data.total_before) + '</td>' +
            '<td class="r">' + money(data.total_after) + '</td>' +
            '<td class="r">' +
            (Number(data.total_after) - Number(data.total_before) > 0 ? '+' : '') +
            money((Number(data.total_after) - Number(data.total_before)).toFixed(2)) +
            '</td>' +
            '</tr>'
        );

        canApply = data.clients.length > 0;
        $table.prop('hidden', false);
        $apply.prop('disabled', busy || !canApply);
    }

    function loadPreview() {
        var period = $period.val();
        if (!period || busy) {
            return;
        }

        busy = true;
        canApply = false;
        $apply.prop('disabled', true);
        $loading.prop('hidden', false);
        $table.prop('hidden', true);
        $tbody.empty();

        $.getJSON('api/billing_preview.php', { period: period })
            .done(function (data) {
                renderPreview(data);
            })
            .fail(showError)
            .always(function () {
                busy = false;
                $loading.prop('hidden', true);
                $apply.prop('disabled', !canApply);
            });
    }

    $filter.on('submit', function (event) {
        event.preventDefault();
        loadPreview();
    });

    $apply.on('click', function () {
        var period = $period.val();
        if (busy || !period) {
            return;
        }

        if (!window.confirm(
            'Перезаписать счета за ' + period +
            ' по новому правилу? Текущие суммы будут заменены.'
        )) {
            return;
        }

        busy = true;
        $apply.prop('disabled', true);
        $loading.prop('hidden', false);

        var refresh_preview = false;

        $.ajax({
            url: 'api/billing_apply.php',
            method: 'POST',
            data: { period: period },
            dataType: 'json'
        })
            .done(function (result) {
                showMessage(
                    'Применено за ' + result.period +
                    ': создано счетов — ' + result.created +
                    ', пересчитано — ' + result.updated +
                    ', без изменений — ' + result.unchanged + '.',
                    false
                );
                canApply = false;
                refresh_preview = true;
            })
            .fail(showError)
            .always(function () {
                busy = false;
                $loading.prop('hidden', true);
                $apply.prop('disabled', !canApply);
                if (refresh_preview) {
                    loadPreview();
                }
            });
    });

    loadPreview();
});
