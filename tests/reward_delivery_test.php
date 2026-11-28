<?php
/**
 * DESTRUCTIVE migration and reward-delivery integration test.
 * YASH_TEST_DB=yash_test_rewards YASH_TEST_ALLOW_RESET=1 php tests/reward_delivery_test.php
 * This resets every application table in the explicitly named disposable DB.
 */
define('YASH_CLI', true);
if (!defined('DB_NAME')) { define('DB_NAME', (string)getenv('YASH_TEST_DB')); }
$allow = defined('YASH_TEST_ALLOW_RESET') ? YASH_TEST_ALLOW_RESET : getenv('YASH_TEST_ALLOW_RESET');
if (!preg_match('/^yash_test_[a-z0-9_]+$/', DB_NAME) || (string)$allow !== '1') {
    fwrite(STDERR, "Refusing to run: select a disposable yash_test_* DB and set YASH_TEST_ALLOW_RESET=1.\n"); exit(1);
}
require __DIR__ . '/../includes/init.php';
require __DIR__ . '/../includes/member_dashboard.php';
require __DIR__ . '/../includes/reward_deliveries.php';
require __DIR__ . '/../install/seed.php';
seed_database(true);
$checks = 0;
function reward_check($condition, $message)
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $message); }
    $checks++; echo 'PASS: ' . $message . "\n";
}
function reward_snapshot()
{
    return [q_all('SELECT * FROM users ORDER BY id'), q_all('SELECT * FROM award_rewards ORDER BY id'),
        q_all('SELECT * FROM commissions ORDER BY id'), q_all('SELECT * FROM wallet_transactions ORDER BY id'),
        q_all('SELECT * FROM payouts ORDER BY id'), q_all('SELECT * FROM payout_statements ORDER BY id'),
        q_all('SELECT * FROM payout_statement_rows ORDER BY id'), q_all('SELECT * FROM weekly_payout_runs ORDER BY period_end'),
        q_all('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'), q_all('SELECT * FROM points_logs ORDER BY id'),
        q_all('SELECT * FROM ranks ORDER BY id'), q_all('SELECT * FROM plan_settings ORDER BY id')];
}
function run_reward_migration()
{
    $sql = file_get_contents(__DIR__ . '/../DATABASE_CHANGES_1.8.57.sql');
    if ($sql === false) { throw new RuntimeException('Missing reward migration.'); }
    $sql = preg_replace('/^\s*--[^\n]*$/m', '', $sql);
    foreach (explode(';', $sql) as $statement) { if (trim($statement) !== '') { q($statement); } }
}
[$ok, $memberId, $memberCode] = register_distributor(['sponsor'=>'YSH100001', 'leg'=>'L',
    'full_name'=>'Delivery Test', 'email'=>'', 'mobile'=>'9876543210', 'password'=>'TestPassword123',
    'dob'=>'', 'marital_status'=>'', 'nationality'=>'Indian', 'address'=>'', 'city'=>'', 'state'=>'', 'pincode'=>'',
    'nominee_name'=>'', 'nominee_relation'=>'', 'bank_holder'=>'', 'bank_account_no'=>'', 'bank_ifsc'=>'',
    'bank_name'=>'', 'bank_branch'=>'', 'aadhaar_no'=>'', 'pan_no'=>'']);
if (!$ok) { throw new RuntimeException('Cannot create test member.'); }
q('UPDATE users SET reward_points=10 WHERE id IN (1,?)', [$memberId]);
q('DELETE FROM award_rewards');
foreach ([[5,'Five point item','item',0,'active'], [10,'Ten point cash','cash',500,'active'],
          [11,'Future item','item',0,'active'], [1,'Inactive item','item',0,'inactive'], [0,'Invalid item','item',0,'active']] as $reward) {
    q('INSERT INTO award_rewards (points,reward_title,reward_type,amount,status,sort_order,created_at) VALUES (?,?,?,?,?,0,?)',
        [$reward[0],$reward[1],$reward[2],$reward[3],$reward[4],now()]);
}
$item = (int)q_val("SELECT id FROM award_rewards WHERE reward_title='Five point item'");
$cash = (int)q_val("SELECT id FROM award_rewards WHERE reward_title='Ten point cash'");
$future = (int)q_val("SELECT id FROM award_rewards WHERE reward_title='Future item'");
$inactive = (int)q_val("SELECT id FROM award_rewards WHERE reward_title='Inactive item'");
q('DROP TABLE reward_delivery_status');
q('DROP TABLE reward_delivery_events');
$before = reward_snapshot();
run_reward_migration();
reward_check(reward_delivery_storage_ready(), 'migration creates usable transactional status and audit tables');
reward_check(reward_snapshot() === $before, 'migration preserves all existing users, rewards, financial records and plan data');
reward_check((int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 0
    && (int)q_val('SELECT COUNT(*) FROM reward_delivery_status') === 0, 'migration invents no deliveries or history');
$visible = member_reached_rewards(10, $memberId);
reward_check(array_column($visible, 'reward_title') === ['Five point item','Ten point cash']
    && array_column($visible, 'delivery_status') === ['not_delivered','not_delivered'],
    'only reached active positive rewards appear, unconfirmed by default');
[$ok] = reward_delivery_set_status($memberId, $future, 'delivered', 1);
reward_check(!$ok && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 0, 'future rewards cannot be marked delivered');
[$ok] = reward_delivery_set_status($memberId, $inactive, 'delivered', 1);
reward_check(!$ok && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 0, 'inactive rewards cannot be marked delivered');
[$ok] = reward_delivery_set_status($memberId, $item, 'delivered', 2);
reward_check(!$ok && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 0, 'a CMS admin is not a valid delivery actor');
[$ok] = reward_delivery_set_status($memberId, $item, 'unexpected', 1);
reward_check(!$ok, 'invalid statuses are rejected');
[$ok] = reward_delivery_set_status($memberId, $item, 'delivered', 1);
reward_check($ok && q_val('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [$memberId,$item]) === 'delivered',
    'an eligible reward can be confirmed delivered');
$visible = member_reached_rewards(10, $memberId);
reward_check($visible[0]['delivery_status'] === 'delivered' && $visible[1]['delivery_status'] === 'not_delivered'
    && member_reached_rewards(10, 1)[0]['delivery_status'] === 'not_delivered', 'status is specific to one member and one reward');
[$ok] = reward_delivery_set_status($memberId, $item, 'delivered', 1);
reward_check($ok && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 1, 'duplicate delivery submissions do not duplicate history');
[$ok] = reward_delivery_set_status($memberId, $item, 'not_delivered', 1);
reward_check($ok && q_val('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [$memberId,$item]) === 'not_delivered'
    && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 2, 'a correction preserves both historical changes');
[$ok] = reward_delivery_set_status($memberId, $item, 'not_delivered', 1);
reward_check($ok && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 2, 'duplicate corrections do not add history');
[$ok] = reward_delivery_set_status($memberId, $item, 'delivered', 1);
q("UPDATE award_rewards SET status='inactive' WHERE id=?", [$item]);
q('UPDATE users SET reward_points=0 WHERE id=?', [$memberId]);
[$corrected] = reward_delivery_set_status($memberId, $item, 'not_delivered', 1);
reward_check($ok && $corrected && (int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 4,
    'a mistaken delivery can be corrected after the reward is inactive or points fall');
$last = q_row('SELECT e.*,s.status AS current_status FROM reward_delivery_events e JOIN reward_delivery_status s ON s.last_event_id=e.id WHERE e.user_id=? AND e.reward_id=?', [$memberId,$item]);
reward_check($last['member_username'] === $memberCode && $last['reward_title'] === 'Five point item'
    && $last['admin_username'] === 'superadmin' && (int)$last['member_points'] === 0
    && $last['status'] === 'not_delivered' && $last['current_status'] === 'not_delivered',
    'latest status points to a complete actor, member, reward and points snapshot');
q("UPDATE award_rewards SET status='active' WHERE id=?", [$item]);
q('UPDATE users SET reward_points=10 WHERE id=?', [$memberId]);
try {
    db_tx(function () use ($cash) {
        [$ok] = reward_delivery_set_status(1, $cash, 'delivered', 1);
        if (!$ok) { throw new RuntimeException('Could not set test delivery.'); }
        throw new RuntimeException('Deliberate rollback');
    });
} catch (RuntimeException $ex) {
    if ($ex->getMessage() !== 'Deliberate rollback') { throw $ex; }
}
reward_check((int)q_val('SELECT COUNT(*) FROM reward_delivery_events') === 4
    && (int)q_val('SELECT COUNT(*) FROM reward_delivery_status WHERE user_id=1 AND reward_id=?', [$cash]) === 0,
    'status and event roll back together if the transaction fails');
reward_check(reward_delivery_has_history('reward_id', $item) && reward_delivery_has_history('user_id', $memberId)
    && !reward_delivery_has_history('reward_id', $future), 'history checks distinguish recorded and unused objects');
$blockedReward = false; $blockedMember = false; $blockedEvent = false;
try { q('DELETE FROM award_rewards WHERE id=?', [$item]); } catch (Throwable $ex) { $blockedReward = true; }
try { q('DELETE FROM users WHERE id=?', [$memberId]); } catch (Throwable $ex) { $blockedMember = true; }
try { q('DELETE FROM reward_delivery_events WHERE id=?', [$last['id']]); } catch (Throwable $ex) { $blockedEvent = true; }
reward_check($blockedReward && $blockedMember && $blockedEvent, 'foreign keys protect reward, member and current audit event from deletion');
$stateBefore = q_all('SELECT * FROM reward_delivery_status ORDER BY user_id,reward_id');
$eventsBefore = q_all('SELECT * FROM reward_delivery_events ORDER BY id');
run_reward_migration();
reward_check(q_all('SELECT * FROM reward_delivery_status ORDER BY user_id,reward_id') === $stateBefore
    && q_all('SELECT * FROM reward_delivery_events ORDER BY id') === $eventsBefore, 'rerunning the migration preserves statuses and history');
reward_check(reward_snapshot() === $before, 'recording and correcting deliveries changes no financial or reward configuration data');
echo 'OK: reward delivery migration and logic (' . $checks . " checks)\n";
