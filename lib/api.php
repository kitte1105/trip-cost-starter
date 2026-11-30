<?php

/**
 * Проверяет HTTP-метод запроса.
 */
function require_api_method(array $allowed_methods): void
{
    $request_method = $_SERVER['REQUEST_METHOD'] ?? '';
    $allowed_methods = array_map('strtoupper', $allowed_methods);
    if (in_array($request_method, $allowed_methods, true)) {
        return;
    }

    header('Allow: ' . implode(', ', $allowed_methods));
    api_error('Метод запроса не поддерживается', 405);
}

/**
 * Проверяет и возвращает положительный целочисленный параметр.
 */
function require_positive_int(array $input, string $key): int
{
    $value = $input[$key] ?? null;
    $validated_value = filter_var($value, FILTER_VALIDATE_INT);

    if ($validated_value === false || $validated_value <= 0) {
        api_error('Параметр ' . $key . ' должен быть положительным целым числом', 400);
    }

    return $validated_value;
}

/**
 * Проверяет и возвращает период в формате YYYY-MM.
 */
function require_period(array $input, string $key = 'period'): string
{
    $period = $input[$key] ?? null;
    if (!is_string($period) || !preg_match('/^(\d{4})-(\d{2})$/', $period, $matches)) {
        api_error('Параметр ' . $key . ' должен иметь формат YYYY-MM', 400);
    }

    $month = (int)$matches[2];
    if ($month < 1 || $month > 12) {
        api_error('Параметр ' . $key . ' содержит некорректный месяц', 400);
    }

    return $period;
}

/**
 * Отправляет JSON-ошибку и завершает запрос.
 */
function api_error(string $message, int $status): never
{
    json_out(['error' => $message], $status);
}
