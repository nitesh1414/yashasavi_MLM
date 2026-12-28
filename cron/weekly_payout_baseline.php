<?php
/**
 * One-time evidence observation for the standalone SQL upgrade. Run after
 * deploying the new code, with all old/non-cooperating writers stopped:
 *   php cron/weekly_payout_baseline.php --capture
 * It is idempotent and does not create reports or change financial balances.
 */
if (PHP_SAPI !== 'cli' || !empty($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== '--capture' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php cron/weekly_payout_baseline.php --capture\n");
    exit(2);
}
if (!defined('YASH_CLI')) { define('YASH_CLI', true); }
require __DIR__ . '/../includes/init.php';

try {
    $result = weekly_capture_initial_evidence();
    echo '[' . $result['observed_at'] . ' ' . APP_TIMEZONE . '] Recorded '
        . (int)$result['users'] . ' current Self BV observation(s); '
        . ($result['plan_captured'] ? 'recorded the saved green threshold' : 'existing threshold history retained')
        . '. No earlier Self BV qualification was inferred.' . PHP_EOL;
} catch (Throwable $e) {
    error_log('Weekly payout evidence capture failed: ' . $e->getMessage());
    fwrite(STDERR, 'Weekly payout evidence capture failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
