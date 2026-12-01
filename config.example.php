<?php

date_default_timezone_set('Asia/Bangkok');

define('DB_HOST',    'localhost');
define('DB_NAME',    'ใส่ชื่อฐานข้อมูล');
define('DB_USER',    'ใส่ชื่อผู้ใช้');
define('DB_PASS',    'ใส่รหัสผ่าน');
define('DB_CHARSET', 'utf8mb4');

function db() {
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;

        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    return $pdo;
}
