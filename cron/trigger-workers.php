<?php

ignore_user_abort(true);
set_time_limit(0);

header('Content-Type: application/json');

echo json_encode([
    'success' => true,
    'message' => 'Workers started'
]);

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

require_once __DIR__ . '/crawl-page-generator.php';
require_once __DIR__ . '/ping-worker.php';
require_once __DIR__ . '/index-checker.php';