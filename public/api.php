<?php
declare(strict_types=1);

try {
    require_once dirname(__DIR__) . '/src/bootstrap.php';
} catch (\CithiBox\AppError $e) {
    http_response_code($e->status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $e->key, 'detail' => $e->detail]);
    exit;
}
\CithiBox\Api::run();
