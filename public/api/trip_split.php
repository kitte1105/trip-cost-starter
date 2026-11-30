<?php
require __DIR__ . '/../../lib/bootstrap.php';
require_once __DIR__ . '/../../lib/api.php';

require_api_method(['GET']);
$trip_id = require_positive_int($_GET, 'trip_id');
$split = calc_trip_split($trip_id);

if ($split === null) {
    api_error('Рейс не найден', 404);
}

json_out($split);
