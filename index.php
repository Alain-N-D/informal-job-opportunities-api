<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/Api.php';

use InformalJobs\Api;
use InformalJobs\HttpError;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

try {
    $api = new Api(InformalJobs\Database::connect());
    $api->handle();
} catch (HttpError $error) {
    Api::sendError($error);
} catch (Throwable $error) {
    error_log((string) $error);
    Api::sendError(new HttpError(500, 'internal_error', 'An unexpected server error occurred.'));
}
