<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Wasmer sets these variables when a database is attached to the app.
$host = getenv('db.fr-roub1.bengt.wasmernet.com');
$port = (int) (getenv('20184') ?: 3306);
$user = getenv('user_bffb870f');
$pass = getenv('pw_ntKnCcvHtOCnaTzWg9kLvrSAfqXyMgpa');
$name = getenv('db_00338396');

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
