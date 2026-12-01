<?php
require __DIR__ . '/../lib/bootstrap.php';

$periods = db()->query(
    'SELECT DISTINCT period FROM invoices ORDER BY period DESC'
)->fetchAll(PDO::FETCH_COLUMN);
$period = isset($_GET['period']) ? $_GET['period'] : '';
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
    $period = $periods ? $periods[0] : date('Y-m');
}

page_header('Счета за месяц');
?>
<h1>Счета за месяц</h1>

<form id="billing-filter" class="filter">
    Месяц:
    <input type="month" name="period" value="<?= h($period) ?>">
    <button type="submit">Показать</button>
</form>

<div id="billing-message" class="msg" hidden></div>
<div id="billing-loading" class="empty" hidden>Загрузка...</div>

<table id="billing-preview" class="grid" hidden>
    <thead>
    <tr>
        <th>Клиент</th>
        <th>Счёт</th>
        <th class="r">Сумма сейчас, ₽</th>
        <th class="r">По новому правилу, ₽</th>
        <th class="r">Разница, ₽</th>
    </tr>
    </thead>
    <tbody></tbody>
</table>

<div class="actions">
    <button id="billing-apply" type="button" disabled>Применить</button>
</div>

<script src="js/billing.js"></script>
<?php page_footer(); ?>
