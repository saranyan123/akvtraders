<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Wasmer sets these variables when a database is attached to the app.
$host = getenv('DB_HOST');
$port = (int) (getenv('DB_PORT') ?: 3306);
$user = getenv('DB_USERNAME');
$pass = getenv('DB_PASSWORD');
$name = getenv('DB_NAME');

if (!$host || !$user || !$name) {
    error_log('Database variables are missing. Attach a MySQL database to the Wasmer app and redeploy.');
    http_response_code(500);
    exit('Database is not configured.');
}

try {
    $conn = new mysqli($host, $user, $pass ?: '', $name, $port);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Database connection failed.');
}