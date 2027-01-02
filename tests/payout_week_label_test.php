<?php
/** Database-free checks for full and compact weekly statement dates.
 * Run: php tests/payout_week_label_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_TIMEZONE', 'Asia/Kolkata');
date_default_timezone_set(APP_TIMEZONE);
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/mlm.php';

$checks = 0;
function week_label_check($actual, $expected, $message)
{
    global $checks;
    if ($actual !== $expected) {
        throw new RuntimeException('FAIL: ' . $message . ' (got ' . var_export($actual, true) . ')');
    }
    $checks++;
    echo 'PASS: ' . $message . "\n";
}

$week = ['period_date' => '2026-09-12'];
week_label_check(payout_statement_week_label($week, true), '06–12 Sep 2026',
    'a completed week uses a compact date range');
week_label_check(payout_statement_week_label($week), 'from Sunday 06 Sep 2026 - to Saturday 12 Sep 2026',
    'the full statement label is unchanged');
week_label_check(payout_statement_week_label(['period_date' => '2027-01-02'], true), '27 Dec 2026 – 02 Jan 2027',
    'a week crossing a year shows the correct year for each date');
week_label_check(payout_statement_week_label(['period_date' => '2027-01-02']), 'from Sunday 27 Dec 2026 - to Saturday 02 Jan 2027',
    'the full cross-year statement label is unchanged');
week_label_check(payout_statement_week_label(['period_date' => '2026-10-03'], true), '27 Sep – 03 Oct 2026',
    'a week crossing a month shows both months');
week_label_check(payout_statement_week_label(['period_date' => '2020-02-29'], true), '23–29 Feb 2020',
    'a leap-day Saturday has the correct start and end dates');
week_label_check(payout_statement_week_label(['period_date' => '2026-09-11'], true), 'Legacy cutoff 11 Sep 2026 (not Sat)',
    'a legacy non-Saturday cutoff displays an explicit warning rather than a fabricated week');
week_label_check(payout_statement_week_label(['period_date' => '2026-09-11']), 'Legacy cutoff 11 Sep 2026 (not a Saturday)',
    'the full legacy label retains its warning');
foreach (['2026-02-30', '0000-00-00', ''] as $invalid) {
    week_label_check(payout_statement_week_label(['period_date' => $invalid], true), 'Legacy: invalid cutoff',
        'an invalid cutoff has a visible compact warning');
    week_label_check(payout_statement_week_label(['period_date' => $invalid]), 'Legacy cutoff (invalid date)',
        'an invalid cutoff retains the full warning');
}
echo 'OK: payout week labels (' . $checks . " checks)\n";
