<?php

/**
 * Получить рейс по идентификатору.
 * Возвращает null, если рейс не найден.
 */
function get_trip(int $trip_id): ?array
{
    $st = db()->prepare('SELECT * FROM trips WHERE id = ?');
    $st->execute([$trip_id]);
    $trip = $st->fetch();

    return $trip === false ? null : $trip;
}

/**
 * Получить грузы рейса, сгруппированные по клиенту.
 * Строки отсортированы по имени клиента.
 */
function get_cargo_by_trip(int $trip_id): array
{
    $st = db()->prepare("SELECT c.client_id, cl.name,
        COUNT(c.id) AS cargo_count,
        SUM(c.weight_kg) AS weight_kg,
        SUM(c.volume_m3) AS volume_m3
        FROM cargo c
        JOIN clients cl ON cl.id = c.client_id
        WHERE c.trip_id = ?
        GROUP BY c.client_id, cl.name
        ORDER BY cl.name, c.client_id");
    $st->execute([$trip_id]);

    return $st->fetchAll();
}

/**
 * Доли клиентов в стоимости рейса.
 *
 * Стоимость делится между клиентами пропорционально весу груза.
 * Возвращает [client_id => [name, weight_kg, share, amount]], share: доля от 0 до 1.
 * Данные берём через get_trip() и get_cargo_by_trip().
 */
function calc_share($trip_id)
{
    $trip_id = (int)$trip_id;
    $trip = get_trip($trip_id);
    if ($trip === null) {
        return [];
    }

    $rows = get_cargo_by_trip($trip_id);

    $total_weight = 0;
    foreach ($rows as $row) {
        $total_weight += $row['weight_kg'];
    }

    $result = [];
    foreach ($rows as $row) {
        $share = $total_weight > 0 ? $row['weight_kg'] / $total_weight : 0;
        $client_id = (int)$row['client_id'];
        $result[$client_id] = [
            'name' => $row['name'],
            'weight_kg' => $row['weight_kg'],
            'share' => $share,
            'amount' => round($trip['cost'] * $share, 2),
        ];
    }

    return $result;
}

/**
 * Сформировать счета клиентов за месяц.
 *
 * Для каждого клиента берутся рейсы месяца (по дате отправления, кроме отменённых) и его доля в каждом из них.
 * Если счёт за месяц уже есть, его строки пересчитываются заново.
 */
function billing_run_period($period)
{
    $db = db();
    $created = 0;
    $updated = 0;

    $db->beginTransaction();
    foreach (get_clients() as $client) {
        $trips = $db->query("SELECT DISTINCT t.id FROM trips t
            JOIN cargo c ON c.trip_id = t.id
            WHERE c.client_id = {$client['id']}
              AND t.departure_date LIKE '{$period}%'
              AND t.status <> 'cancelled'
            ORDER BY t.departure_date")->fetchAll(PDO::FETCH_COLUMN);
        if (!$trips) {
            continue;
        }

        $invoice = $db->query("SELECT * FROM invoices WHERE client_id = {$client['id']} AND period = '{$period}'")->fetch();
        if ($invoice) {
            $invoice_id = $invoice['id'];
            $db->exec("DELETE FROM invoice_lines WHERE invoice_id = $invoice_id");
            $updated++;
        } else {
            $db->exec("INSERT INTO invoices (client_id, period, status, total, created_at)
                VALUES ({$client['id']}, '{$period}', 'draft', 0, datetime('now', 'localtime'))");
            $invoice_id = $db->lastInsertId();
            $created++;
        }

        $total = 0;
        foreach ($trips as $trip_id) {
            $shares = calc_share($trip_id);
            $amount = $shares[$client['id']]['amount'];
            $db->exec("INSERT INTO invoice_lines (invoice_id, trip_id, amount) VALUES ($invoice_id, $trip_id, $amount)");
            $total += $amount;
        }
        $db->exec("UPDATE invoices SET total = $total WHERE id = $invoice_id");
    }
    $db->commit();

    return array('created' => $created, 'updated' => $updated);
}

/**
 * Проверка: значение можно использовать как вес или объём.
 * Некорректными считаются null, нечисловые значения и значения <= 0.
 */
function is_valid_split_value(mixed $value): bool
{
    if (!is_numeric($value)) {
        return false;
    }

    $number = (float)$value;

    return is_finite($number) && $number > 0;
}

/**
 * Выбор метода распределения для рейса: volume, weight или equal.
 * Допустимые методы получаем отдельным запросом к базе.
 * Если предпочтительный метод доступен, используется он.
 * Иначе метод выбирается по приоритету volume, weight, equal.
 *
 * @param string $default Предпочтительный метод: volume, weight или equal.
 */
function choose_split_method(int $trip_id, $default = 'volume'): string
{
    $st = db()->prepare("SELECT
            CASE WHEN SUM(c.volume_m3 IS NULL OR c.volume_m3 <= 0) = 0
                    THEN 'volume,' ELSE '' END
                || CASE WHEN SUM(c.weight_kg IS NULL OR c.weight_kg <= 0) = 0
                    THEN 'weight,' ELSE '' END
                || 'equal' AS methods
        FROM cargo c
        WHERE c.trip_id = ?");
    $st->execute([$trip_id]);
    $methods = explode(',', (string)$st->fetchColumn());

    $default = is_string($default) ? $default : 'volume';
    if (in_array($default, $methods, true)) {
        return $default;
    }

    foreach (['volume', 'weight', 'equal'] as $method) {
        if (in_array($method, $methods, true)) {
            return $method;
        }
    }

    return 'equal';
}

/**
 * Распределяет стоимость между клиентами так, чтобы сумма долей
 * совпадала со стоимостью с точностью до двух знаков.
 * Остаток распределяем по largest remainder, при равенстве — по client_id.
 *
 * @param array $client_units Ключ — client_id, значение — положительная
 *                            основа распределения.
 * @return array Ключ — client_id, значение — share и amount.
 */
function normalize_cost_divided_by_clients(float|int|string $cost, array $client_units): array
{
    $total_units = to_kopecks($cost);

    $units = [];
    foreach ($client_units as $client_id => $unit) {
        if (is_valid_split_value($unit)) {
            $units[$client_id] = (float)$unit;
        }
    }

    if (!$units) {
        return [];
    }

    $unit_sum = array_sum($units);

    $result = [];
    $amounts = [];
    $remainders = [];
    $allocated = 0;

    foreach ($units as $client_id => $unit) {
        $exact = $total_units * ($unit / $unit_sum);
        $whole = (int)floor($exact);
        $result[$client_id] = [
            'share' => $unit / $unit_sum,
        ];
        $amounts[$client_id] = $whole;
        $remainders[$client_id] = $exact - $whole;
        $allocated += $whole;
    }

    $left = $total_units - $allocated;

    uksort($remainders, static function ($a, $b) use ($remainders): int {
        return [$remainders[$b], (int)$a] <=> [$remainders[$a], (int)$b];
    });

    foreach (array_keys($remainders) as $client_id) {
        if ($left <= 0) {
            break;
        }
        $amounts[$client_id]++;
        $left--;
    }

    foreach ($result as $client_id => &$client) {
        $client['amount'] = format_amount_for_json($amounts[$client_id]);
    }
    unset($client);

    return $result;
}

/**
 * Полный расчёт долей рейса по новым правилам.
 * Возвращает null, если рейс не найден.
 *
 * @param string $split_by Предпочтительный метод: volume, weight или equal.
 */
function calc_trip_split(int $trip_id, $split_by = 'volume'): ?array
{
    $trip = get_trip($trip_id);
    if ($trip === null) {
        return null;
    }

    $cargo_rows = get_cargo_by_trip($trip_id);

    $method = choose_split_method($trip_id, $split_by);
    $clients = $cargo_rows;

    $units = [];
    foreach ($clients as $client) {
        $client_key = (int)$client['client_id'];
        $units[$client_key] = match ($method) {
            'volume' => $client['volume_m3'],
            'weight' => $client['weight_kg'],
            default => 1,
        };
    }

    $normalized = normalize_cost_divided_by_clients($trip['cost'], $units);

    foreach ($clients as &$client) {
        $client_key = (int)$client['client_id'];
        $normalized_client = $normalized[$client_key] ?? [
            'share' => 0.0,
            'amount' => format_amount_for_json(0),
        ];
        $client['share'] = $normalized_client['share'];
        $client['amount'] = $normalized_client['amount'];
    }
    unset($client);

    return [
        'trip_id' => (int)$trip['id'],
        'number' => (string)$trip['number'],
        'cost' => format_amount_for_json(to_kopecks($trip['cost'])),
        'basis' => $method,
        'clients' => $clients,
    ];
}

/**
 * Сравнивает текущие счета периода с расчётом по новым правилам без записи
 * в базу данных.
 */
function billing_preview_period(string $period): array
{
    $clients = [];
    $calculated_client_ids = [];
    $total_before_units = 0;
    $total_after_units = 0;
    $get_lines_st = db()->prepare(
        'SELECT amount FROM invoice_lines WHERE invoice_id = ?'
    );

    foreach (get_invoices_by_period($period) as $invoice) {
        $client_id = (int)$invoice['client_id'];
        if (!isset($clients[$client_id])) {
            $clients[$client_id] = [
                'client_id' => $client_id,
                'name' => $invoice['client_name'],
                'invoice_id' => (int)$invoice['id'],
                'invoice_ids' => [],
                'before_units' => 0,
                'after_units' => 0,
            ];
        }

        $clients[$client_id]['invoice_ids'][] = (int)$invoice['id'];
        $invoice_units = to_kopecks($invoice['total']);
        $clients[$client_id]['before_units'] += $invoice_units;
        $clients[$client_id]['after_units'] += $invoice_units;
        $total_before_units += $invoice_units;
        $total_after_units += $invoice_units;
    }

    foreach (get_calculated_invoices_by_period($period) as $calculated_invoice) {
        $client_id = $calculated_invoice['client_id'];
        $calculated_client_ids[$client_id] = true;
        if (!isset($clients[$client_id])) {
            $clients[$client_id] = [
                'client_id' => $client_id,
                'name' => $calculated_invoice['client_name'],
                'invoice_id' => null,
                'invoice_ids' => [],
                'before_units' => 0,
                'after_units' => 0,
            ];
        }

        $calculated_total_units = to_kopecks($calculated_invoice['total']);
        $total_after_units -= $clients[$client_id]['after_units'];
        $clients[$client_id]['after_units'] = $calculated_total_units;
        $total_after_units += $calculated_total_units;
    }

    foreach ($clients as $client_id => &$client) {
        if (
            isset($calculated_client_ids[$client_id])
            || !$client['invoice_ids']
        ) {
            continue;
        }

        $lines_total_units = 0;
        foreach ($client['invoice_ids'] as $invoice_id) {
            $get_lines_st->execute([$invoice_id]);
            foreach ($get_lines_st->fetchAll() as $line) {
                $lines_total_units += to_kopecks($line['amount']);
            }
        }

        $total_after_units += $lines_total_units - $client['after_units'];
        $client['after_units'] = $lines_total_units;
    }
    unset($client);

    $result_clients = [];

    foreach ($clients as $client) {
        $diff_units = $client['after_units'] - $client['before_units'];
        $result_clients[] = [
            'client_id' => $client['client_id'],
            'name' => $client['name'],
            'invoice_id' => $client['invoice_id'],
            'before' => format_amount_for_json($client['before_units']),
            'after' => format_amount_for_json($client['after_units']),
            'diff' => format_amount_for_json($diff_units),
        ];
    }

    return [
        'period' => $period,
        'clients' => $result_clients,
        'total_before' => format_amount_for_json($total_before_units),
        'total_after' => format_amount_for_json($total_after_units),
    ];
}

/**
 * Применяет новый расчёт счетов за период в существующих таблицах.
 * Для счета без нового расчёта сверяет итог с суммой строк по рейсам.
 */
function billing_apply_period(string $period): array
{
    $db = db();
    $db->beginTransaction();

    try {
        $calculated_invoices = [];

        foreach (get_calculated_invoices_by_period($period) as $invoice) {
            $client_id = $invoice['client_id'];
            $calculated_invoices[$client_id] = $invoice;
        }

        $existing_invoices = get_invoices_by_period($period);
        $invoices_by_client = [];
        foreach ($existing_invoices as $invoice) {
            $client_id = (int)$invoice['client_id'];
            if (!isset($invoices_by_client[$client_id])) {
                $invoices_by_client[$client_id] = $invoice;
            }
        }

        $created = 0;
        $updated = 0;
        $reconciled = 0;
        $unchanged = 0;

        $insert_invoice_st = $db->prepare("INSERT INTO invoices
            (client_id, period, status, total, created_at)
            VALUES (?, ?, 'draft', ?, datetime('now', 'localtime'))");
        $delete_lines_st = $db->prepare(
            'DELETE FROM invoice_lines WHERE invoice_id = ?'
        );
        $insert_line_st = $db->prepare("INSERT INTO invoice_lines
            (invoice_id, trip_id, amount)
            VALUES (?, ?, ?)");
        $update_total_st = $db->prepare(
            'UPDATE invoices SET total = ? WHERE id = ?'
        );
        $get_lines_st = $db->prepare("SELECT trip_id, amount
            FROM invoice_lines
            WHERE invoice_id = ?
            ORDER BY trip_id, id");

        foreach ($calculated_invoices as $client_id => $calculated_invoice) {
            if (isset($invoices_by_client[$client_id])) {
                $invoice_id = (int)$invoices_by_client[$client_id]['id'];
                $current_total_units = to_kopecks(
                    $invoices_by_client[$client_id]['total']
                );

                $get_lines_st->execute([$invoice_id]);
                $current_lines = $get_lines_st->fetchAll();
                $current_lines_by_trip = [];
                foreach ($current_lines as $line) {
                    $current_lines_by_trip[(int)$line['trip_id']][] =
                        to_kopecks($line['amount']);
                }

                $expected_lines = [];
                foreach ($calculated_invoice['invoice_lines'] as $line) {
                    $expected_lines[$line['trip_id']] =
                        to_kopecks($line['amount']);
                }
                ksort($expected_lines);
                $actual_lines_match = count($current_lines) === count($expected_lines);
                if ($actual_lines_match) {
                    foreach ($expected_lines as $trip_id => $amount_units) {
                        if (
                            ($current_lines_by_trip[$trip_id] ?? [])
                            !== [$amount_units]
                        ) {
                            $actual_lines_match = false;
                            break;
                        }
                    }
                }

                if (
                    $actual_lines_match
                    && $current_total_units ===
                        to_kopecks($calculated_invoice['total'])
                ) {
                    $unchanged++;
                    continue;
                }

                $delete_lines_st->execute([$invoice_id]);
                foreach ($expected_lines as $trip_id => $amount_units) {
                    $insert_line_st->execute([
                        $invoice_id,
                        $trip_id,
                        format_amount_for_json($amount_units),
                    ]);
                }
                $update_total_st->execute([
                    $calculated_invoice['total'],
                    $invoice_id,
                ]);
                $updated++;
                continue;
            }

            $insert_invoice_st->execute([
                $client_id,
                $period,
                $calculated_invoice['total'],
            ]);
            $invoice_id = (int)$db->lastInsertId();

            foreach ($calculated_invoice['invoice_lines'] as $line) {
                $insert_line_st->execute([
                    $invoice_id,
                    $line['trip_id'],
                    $line['amount'],
                ]);
            }
            $created++;
        }

        foreach ($existing_invoices as $invoice) {
            $client_id = (int)$invoice['client_id'];
            if (isset($calculated_invoices[$client_id])) {
                continue;
            }

            $get_lines_st->execute([(int)$invoice['id']]);
            $current_lines = $get_lines_st->fetchAll();
            $lines_total_units = 0;
            foreach ($current_lines as $line) {
                $lines_total_units += to_kopecks($line['amount']);
            }

            $invoice_total_units = to_kopecks($invoice['total']);
            if ($lines_total_units === $invoice_total_units) {
                $unchanged++;
                continue;
            }

            $update_total_st->execute([
                format_amount_for_json($lines_total_units),
                (int)$invoice['id'],
            ]);
            $reconciled++;
        }

        $db->commit();

        return [
            'created' => $created,
            'updated' => $updated,
            'reconciled' => $reconciled,
            'unchanged' => $unchanged,
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $exception;
    }
}
