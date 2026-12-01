<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$once = in_array('--once', $argv, true);
$store = eventStore();
do {
    try {
        $now = utcNow();
        if ($store->runDue($now)) { echo $now->format(DATE_ATOM) . " scheduled event generated\n"; }
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        if ($once) { exit(1); }
    }
    if (!$once) { sleep(2); }
} while (!$once);
