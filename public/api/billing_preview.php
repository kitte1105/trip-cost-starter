<?php
require __DIR__ . '/../../lib/bootstrap.php';
require_once __DIR__ . '/../../lib/api.php';

require_api_method(['GET']);
$period = require_period($_GET);

json_out(billing_preview_period($period));
