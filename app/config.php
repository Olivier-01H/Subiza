<?php
declare(strict_types=1);

return [
    'dsn' => getenv('SUBIZA_DSN') ?: 'mysql:host=127.0.0.1;dbname=subiza_db;charset=utf8mb4',
    'db_user' => getenv('SUBIZA_DB_USER') ?: 'root',
    'db_password' => getenv('SUBIZA_DB_PASSWORD') ?: '',
    'upload_dir' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads',
    'max_upload_bytes' => 5 * 1024 * 1024,
];
