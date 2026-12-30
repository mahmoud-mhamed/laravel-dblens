<?php

/* For CI: waits until the server in DBLENS_TEST_DB_URL answers, and creates its database. */
$url = parse_url(getenv('DBLENS_TEST_DB_URL'));
$database = ltrim($url['path'], '/');
$dsn = match ($url['scheme']) {
    'pgsql' => "pgsql:host={$url['host']};port={$url['port']};dbname=postgres",
    'sqlsrv' => "sqlsrv:Server={$url['host']},{$url['port']};TrustServerCertificate=1",
    default => "mysql:host={$url['host']};port={$url['port']}",
};

for ($try = 1; ; $try++) {
    try {
        $pdo = new PDO($dsn, $url['user'], $url['pass'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        break;
    } catch (PDOException $e) {
        if ($try === 60) {
            fwrite(STDERR, "No answer after {$try} tries: {$e->getMessage()}\n");
            exit(1);
        }
        sleep(2);
    }
}
$pdo->exec("CREATE DATABASE {$database}");
echo $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), "\n";
