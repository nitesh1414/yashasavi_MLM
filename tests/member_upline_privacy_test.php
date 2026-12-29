<?php
/** Database-free tests for upline membership and safe note summaries.
 * Run: php tests/member_upline_privacy_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = [];
for ($id = 1; $id <= 1205; $id++) {
    $fixture[$id] = ['id' => $id, 'placement_id' => $id - 1, 'sponsor_id' => 0];
}
// An imported placement link may not agree with the materialized path.
// Both chains below also contain cycles; neither may loop forever.
$fixture[1200]['placement_id'] = 3001;
$fixture[3001] = ['id' => 3001, 'placement_id' => 3002, 'sponsor_id' => 0];
$fixture[3002] = ['id' => 3002, 'placement_id' => 3001, 'sponsor_id' => 0];
$fixture[2001] = ['id' => 2001, 'placement_id' => 0, 'sponsor_id' => 2002,
    'username' => 'YSH002001', 'full_name' => 'Current Sponsor'];
$fixture[2002] = ['id' => 2002, 'placement_id' => 0, 'sponsor_id' => 2001];
$batchQueries = 0; $singleQueries = 0; $checks = 0;
function q_all($sql, $params = [])
{
    global $fixture, $batchQueries;
    if (strpos($sql, 'FROM users WHERE id IN') === false || count($params) > 500) {
        throw new RuntimeException('Unexpected batch lookup');
    }
    $batchQueries++;
    $rows = [];
    foreach ($params as $id) { if (isset($fixture[(int)$id])) { $rows[] = $fixture[(int)$id]; } }
    return $rows;
}
function q_row($sql, $params = [])
{
    global $fixture, $singleQueries;
    if (strpos($sql, 'FROM users WHERE id =') === false) { throw new RuntimeException('Unexpected single lookup'); }
    $singleQueries++;
    $row = $fixture[(int)$params[0]] ?? null;
    if ($row && strpos($sql, 'SELECT username, full_name FROM users') === 0) {
        return ['username' => $row['username'], 'full_name' => $row['full_name']];
    }
    return $row;
}
function privacy_check($ok, $message)
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL: ' . $message); }
    $checks++;
    echo 'PASS: ' . $message . "\n";
}
require __DIR__ . '/../includes/member_upline_privacy.php';

$viewer = ['id' => 1206, 'placement_id' => 1205, 'sponsor_id' => 2001,
    'path' => '/' . implode('/', range(1, 1206)) . '/'];
$upline = member_upline_users($viewer);
privacy_check(count($upline) === 1209 && isset($upline[1], $upline[1205], $upline[2001], $upline[2002], $upline[3001], $upline[3002])
    && !isset($upline[1206]), 'both independent chains and inconsistent path ancestors are protected, without the viewer');
privacy_check($batchQueries === 3 && $singleQueries === 4, 'deep placement paths are batched and cycles terminate');
privacy_check(member_upline_users($viewer) === $upline && $batchQueries === 3 && $singleQueries === 4,
    'repeated membership checks use the per-request cache');

privacy_check(member_current_sponsor($viewer) === ['username' => 'YSH002001', 'full_name' => 'Current Sponsor'],
    'the direct sponsor lookup returns only the current sponsor ID and name');
$queriesBeforeEmpty = $singleQueries;
privacy_check(member_current_sponsor(['sponsor_id' => null]) === null && $singleQueries === $queriesBeforeEmpty,
    'members without sponsors need no lookup');
privacy_check(member_current_sponsor(['sponsor_id' => 999999]) === null && $singleQueries === $queriesBeforeEmpty + 1,
    'a missing sponsor record does not invent a sponsor');

$fixed = 'KYC or bank details are incomplete; income remains unpaid.';
privacy_check(member_private_text($fixed) === $fixed, 'fixed system payout reasons remain available');
privacy_check(member_private_text('') === '' && member_private_text(null) === '', 'empty notes remain empty');
privacy_check(member_private_text('Sponsor income — Personally sponsored member YSH100999 completed joining BV')
    === 'A personally sponsored member completed joining BV.', 'system commission notes use a fixed identity-free summary');
privacy_check(member_private_text('Payout request RPT100000 rejected — amount refunded to wallet')
    === 'Payout request rejected; amount refunded to wallet.', 'refund notes retain their meaning without variable identifiers');
foreach (['Former sponsor YSH100123', 'Alias in an old language: आशा', 'Private contact: 9999988888', "bad byte \xFF"] as $text) {
    privacy_check(member_private_text($text) === 'Details available from support.', 'unknown or malformed free text is not copied to the member');
}
echo 'OK: member upline privacy (' . $checks . " checks)\n";
