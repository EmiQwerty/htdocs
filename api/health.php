<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_method(array('GET'));
enforce_rate_limit('api_health', 60, 60);
api_json(array('status' => 'ok'), 200, 'no-store');
