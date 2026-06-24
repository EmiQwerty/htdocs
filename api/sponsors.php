<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
require_method(array('GET'));
enforce_rate_limit('api_sponsors', 20, 60);
api_error('Endpoint non disponibile.', 404);
