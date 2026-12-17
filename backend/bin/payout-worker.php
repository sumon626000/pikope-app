<?php
declare(strict_types=1);

// Hostinger cron (once per minute): php /path/to/backend/bin/payout-worker.php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/src/bootstrap.php';
try {
    App\ChaoPaoPayout::runQueue();
    echo "Payout queue checked.\n";
} catch (Throwable) {
    // Keep merchant credentials and provider responses out of cron output.
    fwrite(STDERR,"Payout queue check failed. Check admin payout statuses.\n");
    exit(1);
}
