<?php
declare(strict_types=1);

$db = 'down';
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_NAME')),
        getenv('DB_USER'),
        getenv('DB_PASSWORD'),
        [PDO::ATTR_TIMEOUT => 3]
    );
    $db = 'up';
} catch (PDOException $e) {
    error_log($e->getMessage());
}

header('Content-Type: text/plain; charset=utf-8');
echo "php: ok\ndb: {$db}\n";
