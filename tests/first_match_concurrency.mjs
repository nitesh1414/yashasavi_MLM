/*
 * DESTRUCTIVE first-match concurrency tests. Only use a disposable yash_test_*
 * database, never a live site. Each setup drops and reseeds its tables.
 * YASH_TEST_DB=yash_test_first_match_race YASH_TEST_ALLOW_RESET=1 \
 *   PHP_BIN=php node tests/first_match_concurrency.mjs
 */
import { spawn } from 'node:child_process';
import { access, mkdtemp, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const name = process.env.YASH_TEST_DB || '';
if (!/^yash_test_[a-z0-9_]+$/.test(name) || process.env.YASH_TEST_ALLOW_RESET !== '1') {
  throw new Error('Refusing to run without a disposable yash_test_* DB and YASH_TEST_ALLOW_RESET=1.');
}
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const php = process.env.PHP_BIN || 'php';
const quote = value => JSON.stringify(value);
const bootstrap = `define('YASH_CLI',true); define('DB_NAME',${quote(name)}); require ${quote(root + '/includes/init.php')}; `;
function run(code) {
  return new Promise((resolve, reject) => {
    let out = '', err = '';
    const child = spawn(php, ['-r', bootstrap + code]);
    child.stdout.on('data', chunk => out += chunk);
    child.stderr.on('data', chunk => err += chunk);
    child.on('error', reject);
    child.on('close', status => status === 0 ? resolve(out.trim()) : reject(new Error(err || out || `PHP exit ${status}`)));
  });
}
async function json(expression) { return JSON.parse(await run(`echo json_encode(${expression});`)); }
let checks = 0;
function check(condition, message) {
  if (!condition) throw new Error('FAIL: ' + message);
  checks++; console.log('PASS: ' + message);
}

async function setup(parentActive) {
  const code = `require ${quote(root + '/install/seed.php')}; seed_database(true);
    function race_member($name,$sponsor,$parent,$leg) {
      [$ok,$id,$message]=register_distributor(['sponsor'=>(string)$sponsor,'placement'=>$parent,'placement_leg'=>$leg,'leg'=>$leg,
        'full_name'=>$name,'email'=>'','mobile'=>'9876543210','password'=>'TestPassword123','dob'=>'','marital_status'=>'',
        'nationality'=>'Indian','address'=>'','city'=>'','state'=>'','pincode'=>'','nominee_name'=>'','nominee_relation'=>'',
        'bank_holder'=>'','bank_account_no'=>'','bank_ifsc'=>'','bank_name'=>'','bank_branch'=>'','aadhaar_no'=>'','pan_no'=>'']);
      if (!$ok) { throw new RuntimeException($message); } return $id;
    }
    function race_order($member,$name,$approve) {
      q("INSERT INTO orders (order_no,user_id,total_bv,payment_mode,payment_status,status,created_at)
         VALUES (?,?,3000,'bank_transfer','paid','pending',?)",[$name,$member,now()]);
      $id=(int)db()->lastInsertId();
      if ($approve && !approve_order($id,1)[0]) { throw new RuntimeException('Fixture order failed'); }
      return $id;
    }
    $a=race_member('A',1,1,'L'); $b=race_member('B',$a,$a,'L');
    $d=race_member('D',$b,$b,'L'); $e=race_member('E',$b,$b,'R');
    if (${parentActive ? 'true' : 'false'}) { race_order($a,'RACE-A',true); }
    race_order($b,'RACE-B',true); race_order($d,'RACE-D',true);
    $last=race_order($e,'RACE-E',false);
    echo json_encode(['a'=>$a,'b'=>$b,'last'=>$last]);`;
  return JSON.parse(await run(code));
}

async function state(fixture) {
  return json(`q_row("SELECT
    (SELECT sponsor_id FROM users WHERE id=${fixture.b}) sponsor_id,
    (SELECT placement_id FROM users WHERE id=${fixture.b}) placement_id,
    (SELECT first_bonus_status FROM income_matching_state WHERE user_id=${fixture.b}) bonus_status,
    (SELECT COUNT(*) FROM income_first_match_evidence WHERE user_id=${fixture.b}) evidence_count,
    (SELECT eligible FROM income_first_match_evidence WHERE user_id=${fixture.b}) eligible,
    (SELECT placement_parent_id FROM income_first_match_evidence WHERE user_id=${fixture.b}) recorded_parent,
    (SELECT sponsor_id FROM income_first_match_evidence WHERE user_id=${fixture.b}) recorded_sponsor,
    (SELECT COUNT(*) FROM commissions WHERE user_id=${fixture.a} AND type='sponsor_matching') bonus_count,
    (SELECT COALESCE(SUM(amount),0) FROM commissions WHERE user_id=${fixture.a} AND type='sponsor_matching') bonus_amount,
    (SELECT COUNT(*) FROM commissions WHERE user_id=${fixture.b} AND type='binary') matching_count")`);
}

// Keep the first transaction open after its write, and verify that the
// contender waits for the shared income mutex before checking the outcome.
async function race(firstCode, secondExpression) {
  const dir = await mkdtemp(path.join(os.tmpdir(), 'yash-first-match-race-'));
  const ready = path.join(dir, 'ready'), started = path.join(dir, 'started'), release = path.join(dir, 'release');
  const first = run(`db_tx(function() {
    ${firstCode}
    if (file_put_contents(${quote(ready)},'ready') === false) { throw new RuntimeException('Cannot signal lock'); }
    $deadline=microtime(true)+20;
    while (!is_file(${quote(release)})) {
      if (microtime(true)>$deadline) { throw new RuntimeException('Lock test timed out'); }
      clearstatcache(true,${quote(release)}); usleep(20000);
    }
  });`);
  let second;
  try {
    const wait = async (file, message) => {
      for (let i = 0; i < 400; i++) {
        try { await access(file); return; } catch { await delay(25); }
      }
      throw new Error(message);
    };
    await Promise.race([wait(ready, 'First transaction did not acquire its lock'),
      first.then(() => { throw new Error('First transaction exited early'); })]);
    let completed = false;
    second = run(`file_put_contents(${quote(started)},'started'); echo json_encode(${secondExpression});`).then(JSON.parse);
    second.then(() => { completed = true; }, () => { completed = true; });
    await Promise.race([wait(started, 'Contending transaction did not start'), second.then(() => {})]);
    await delay(1000);
    const blocked = !completed;
    await writeFile(release, 'release');
    const [, result] = await Promise.all([first, second]);
    return { blocked, result };
  } finally {
    await writeFile(release, 'release').catch(() => {});
    await first.catch(() => {});
    if (second) await second.catch(() => {});
    await rm(dir, { recursive: true, force: true });
  }
}

// An eligible first match commits before a competing sponsor edit.
let f = await setup(true);
let result = await race(`$r=approve_order(${f.last},1); if (!$r[0]) { throw new RuntimeException('First approval failed'); }`,
  `db_tx(function(){income_rules_ready(true); q('UPDATE users SET sponsor_id=1 WHERE id=?',[${f.b}]); return true;})`);
let s = await state(f);
check(result.blocked && result.result, 'sponsor change waits for an in-flight first match');
check(+s.sponsor_id === 1 && +s.recorded_parent === f.a && +s.recorded_sponsor === f.a && +s.eligible === 1,
  'first-match evidence reflects the direct sponsor before the later edit');
check(+s.bonus_count === 1 && +s.bonus_amount === 225 && s.bonus_status === 'paid',
  'the original eligible parent receives one bonus after the later sponsor edit');

// An edit committing before the first match makes the same child ineligible.
f = await setup(true);
result = await race(`income_rules_ready(true); q('UPDATE users SET sponsor_id=1 WHERE id=?',[${f.b}]);`,
  `approve_order(${f.last},1)`);
s = await state(f);
check(result.blocked && result.result[0], 'first-match approval waits for an in-flight sponsor change');
check(+s.recorded_parent === f.a && +s.recorded_sponsor === 1 && +s.eligible === 0 && s.bonus_status === 'none',
  'first-match evidence reflects the committed nonqualifying sponsor');
check(+s.bonus_count === 0 && +s.matching_count === 1, 'the child receives matching income but the non-sponsoring parent receives no bonus');

// A placement move racing with the first pair must serialize too. The
// member's sponsor stays A while the whole subtree moves to the root's right.
f = await setup(true);
result = await race(`$r=approve_order(${f.last},1); if (!$r[0]) { throw new RuntimeException('First approval failed'); }`,
  `move_user_position(${f.b},1,'R',1)`);
s = await state(f);
check(result.blocked && result.result[0], 'placement move waits for an in-flight first match');
check(+s.placement_id === 1 && +s.sponsor_id === f.a && +s.recorded_parent === f.a
  && +s.recorded_sponsor === f.a && +s.eligible === 1, 'a later move does not rewrite the qualifying first-pair relationship');
check(+s.bonus_count === 1 && +s.bonus_amount === 225 && s.bonus_status === 'paid',
  'a later move does not reverse or duplicate the qualifying bonus');

f = await setup(true);
result = await race(`$r=move_user_position(${f.b},1,'R',1); if (!$r[0]) { throw new RuntimeException('First move failed: '.$r[1]); }`,
  `approve_order(${f.last},1)`);
s = await state(f);
check(result.blocked && result.result[0], 'first-match approval waits for an in-flight placement move');
check(+s.placement_id === 1 && +s.sponsor_id === f.a && +s.recorded_parent === 1
  && +s.recorded_sponsor === f.a && +s.eligible === 0 && s.bonus_status === 'none',
  'the committed move is reflected when the first pair occurs');
check(+s.bonus_count === 0 && +s.matching_count === 1,
  'the former parent gets no first-match bonus after the move, while matching income remains');

// Two attempts to approve the same order cannot create two first-match payouts.
f = await setup(true);
const approvals = await Promise.all([json(`approve_order(${f.last},1)`), json(`approve_order(${f.last},1)`)]);
s = await state(f);
check(approvals.filter(value => value[0]).length === 1, 'concurrent approval succeeds exactly once');
check(+s.evidence_count === 1 && +s.bonus_count === 1 && +s.bonus_amount === 225 && +s.matching_count === 1,
  'concurrent approval creates one decision, one matching income and one bonus');

// A deferred bonus also settles only once if parent activation is repeated.
f = await setup(false);
await json(`approve_order(${f.last},1)`);
s = await state(f);
check(s.bonus_status === 'pending_parent' && +s.bonus_count === 0, 'fixture has one qualifying bonus waiting for its parent');
result = await race(`$r=income_change_member_status(${f.a},'activate'); if (!$r[0]) { throw new RuntimeException('Activation failed'); }`,
  `income_change_member_status(${f.a},'activate')`);
s = await state(f);
check(result.blocked && result.result[0], 'a second activation waits for the pending-bonus settlement');
check(+s.evidence_count === 1 && +s.bonus_count === 1 && +s.bonus_amount === 225 && s.bonus_status === 'paid',
  'repeated activation settles the eligible first-match bonus once');
console.log(`OK: first-match concurrency (${checks} checks)`);
