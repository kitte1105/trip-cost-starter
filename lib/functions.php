<?php

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function money($x)
{
    return number_format((float)$x, 2, ',', ' ');
}

/**
 * Форматирует сумму для JSON с двумя знаками после точки.
 */
function format_amount_for_json(int $amount_kopecks): string
{
    return number_format($amount_kopecks / 100, 2, '.', '');
}

/**
 * Переводит денежную сумму в целое количество копеек.
 */
function to_kopecks(float|int|string $amount): int
{
    return (int)round((float)$amount * 100);
}

function num($x, $decimals = 0)
{
    return number_format((float)$x, $decimals, ',', ' ');
}

function get_clients()
{
    return db()->query("SELECT * FROM clients ORDER BY name")->fetchAll();
}

/**
 * Получить счета за период вместе с именами клиентов.
 */
function get_invoices_by_period(string $period): array
{
    $st = db()->prepare("SELECT i.*, cl.name AS client_name
        FROM invoices i
        JOIN clients cl ON cl.id = i.client_id
        WHERE i.period = ?
        ORDER BY cl.name, i.id");
    $st->execute([$period]);

    return $st->fetchAll();
}

function get_success_trip_ids(string $period): array
{
    $statuses = array_map(
        static fn(TripStatus $status): string => $status->value,
        TripStatus::successfulStatuses()
    );
    $status_placeholders = implode(', ', array_fill(0, count($statuses), '?'));
    $trip_st = db()->prepare("SELECT t.id
        FROM trips t
        WHERE t.departure_date LIKE ?
          AND t.status IN ($status_placeholders)
          AND EXISTS (SELECT 1 FROM cargo c WHERE c.trip_id = t.id)
        ORDER BY t.departure_date, t.id");
    $trip_st->execute(array_merge([$period . '%'], $statuses));

    return $trip_st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Рассчитать суммы счетов клиентов за период без записи в базу.
 *
 * @return array<int, array{
 *     client_id: int,
 *     client_name: string,
 *     period: string,
 *     total: string,
 *     invoice_lines: array<int, array{
 *         trip_id: int,
 *         amount: string
 *     }>
 * }>
 */
function get_calculated_invoices_by_period(
    string $period,
    string $split_by = 'volume'
): array
{
    $calculated_invoices = [];

    foreach (get_success_trip_ids($period) as $trip_id) {
        $split = calc_trip_split((int)$trip_id, $split_by);
        if ($split === null) {
            continue;
        }

        foreach ($split['clients'] as $split_client) {
            $client_id = (int)$split_client['client_id'];
            if (!isset($calculated_invoices[$client_id])) {
                $calculated_invoices[$client_id] = [
                    'client_id' => $client_id,
                    'client_name' => $split_client['name'],
                    'period' => $period,
                    'total_units' => 0,
                    'invoice_lines' => [],
                ];
            }

            $calculated_invoices[$client_id]['total_units'] +=
                to_kopecks($split_client['amount']);
            $calculated_invoices[$client_id]['invoice_lines'][] = [
                'trip_id' => (int)$trip_id,
                'amount' => $split_client['amount'],
            ];
        }
    }

    foreach ($calculated_invoices as &$invoice) {
        $invoice['total'] = format_amount_for_json($invoice['total_units']);
        unset($invoice['total_units']);
    }
    unset($invoice);

    return array_values($calculated_invoices);
}

function trip_status_name($status)
{
    return TripStatus::tryFrom((string)$status)?->label() ?? $status;
}

function invoice_status_name($status)
{
    return InvoiceStatus::tryFrom((string)$status)?->label() ?? $status;
}

function format_dt($dt)
{
    if (!$dt) {
        return '';
    }
    return date('d.m.Y H:i', strtotime($dt));
}

function json_out($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function page_header($title)
{
    $menu = array(
        'index.php' => 'Рейсы',
        'invoices.php' => 'Счета',
        'billing.php' => 'Счета за месяц',
        'load_report.php' => 'Загрузка машин',
    );
    $current = basename($_SERVER['SCRIPT_NAME']);

    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8">';
    echo '<title>' . h($title) . '</title>';
    echo '<link rel="stylesheet" href="css/app.css">';
    echo '<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>';
    echo '<script src="js/app.js"></script>';
    echo '</head><body>';
    echo '<div class="top"><span class="logo">Рейсы и счета</span>';
    foreach ($menu as $url => $name) {
        echo '<a href="' . $url . '"' . ($url == $current ? ' class="active"' : '') . '>' . h($name) . '</a>';
    }
    echo '</div><div class="page">';
}

function page_footer()
{
    echo '</div></body></html>';
}
