<?php
// Run from cron (command line only). Checks every approved clan and stores war data.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require __DIR__ . '/lib.php';

try {
    $db = db();
    // Skip this run if the previous one is still working.
    $lock = fopen(data_dir() . '/collect.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        echo date('Y-m-d H:i:s') . " previous run still active, skipped\n";
        exit(0);
    }
    $started = microtime(true);
    $results = collect_all($db);
    if (!$results) {
        echo date('Y-m-d H:i:s') . " no approved clans (run setup.php)\n";
    }
    $failed = false;
    foreach ($results as $tag => list($status, $info)) {
        echo date('Y-m-d H:i:s') . " $tag $status: $info\n";
        $failed = $failed || $status === 'error';
    }
    // Watch this number: near 60 seconds it is time to check clans in parallel.
    printf("%s run finished in %.1f s\n", date('Y-m-d H:i:s'), microtime(true) - $started);
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' fatal: ' . $e->getMessage() . "\n");
    exit(2);
}
