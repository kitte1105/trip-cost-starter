<?php
require __DIR__ . '/../../lib/bootstrap.php';
require_once __DIR__ . '/../../lib/api.php';

require_api_method(['POST']);
$period = require_period($_POST);

$result = billing_apply_period($period);

json_out([
    'period' => $period,
    'created' => $result['created'],
    'updated' => $result['updated'],
    'reconciled' => $result['reconciled'],
    'unchanged' => $result['unchanged'],
]);
