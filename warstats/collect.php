<?php
// Run from cron (command line only). Polls the API and stores war data.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require __DIR__ . '/lib.php';

try {
    $db = db();
    list($status, $info) = collect($db, true);
    echo date('Y-m-d H:i:s') . " $status: $info\n";
    exit($status === 'error' ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' fatal: ' . $e->getMessage() . "\n");
    exit(2);
}
