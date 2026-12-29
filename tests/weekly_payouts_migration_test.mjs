/*
 * DESTRUCTIVE standalone migration rehearsal. This drops/reseeds all tables
 * in a dedicated, disposable yash_test_* database; NEVER use real data.
 * Requires Node.js, mysql2, PHP CLI + PDO MySQL, and the test DB configured
 * for PHP in config.local.php (or the corresponding default connection).
 *
 * YASH_TEST_DB=yash_test_weekly_migration YASH_TEST_ALLOW_RESET=1 \
 *   node tests/weekly_payouts_migration_test.mjs
 * PHP_BIN may select a PHP executable. An optional YASH_TEST_PROJECT_ROOT
 * permits running a copy of this test from a separate Node dependencies dir.
 */
import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import mysql from 'mysql2/promise';

const name = process.env.YASH_TEST_DB || '';
if (!/^yash_test_[a-z0-9_]+$/.test(name) || process.env.YASH_TEST_ALLOW_RESET !== '1') {
  throw new Error('Refusing to run without a disposable yash_test_* database and YASH_TEST_ALLOW_RESET=1.');
}
const root = process.env.YASH_TEST_PROJECT_ROOT ? path.resolve(process.env.YASH_TEST_PROJECT_ROOT)
  : path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const php = process.env.PHP_BIN || 'php';
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', port: Number(process.env.DB_PORT || 3306),
  user: process.env.DB_USER || 'root', password: process.env.DB_PASS || '', database: name, dateStrings: true, multipleStatements: true });
const bootstrap = `define('DB_NAME',${JSON.stringify(name)}); `;
const guardTable = 'yash_test_connection_' + randomBytes(8).toString('hex');
const guardValue = randomBytes(24).toString('hex');
let checks = 0, guardCreated = false;
const equal = (a,b) => JSON.stringify(a) === JSON.stringify(b);
function check(ok, message) { if (!ok) throw new Error('FAIL: ' + message); checks++; console.log('PASS: ' + message); }
async function rows(sql, args = []) { return (await db.query(sql,args))[0]; }
async function one(sql, args = []) { return (await rows(sql,args))[0]; }
async function value(sql, args = []) { return Object.values(await one(sql,args))[0]; }
function runPhp(code) {
  return new Promise((resolve,reject) => {
    const child = spawn(php,['-r',bootstrap + code],{cwd:root}); let out='',err='';
    child.stdout.on('data',data => out += data); child.stderr.on('data',data => err += data);
    child.on('error',reject); child.on('close',status => resolve({status,out,err}));
  });
}
async function runPhpOk(code) {
  const result = await runPhp(code);
  if (result.status !== 0) throw new Error('PHP test command failed: ' + (result.err || result.out));
  return result.out.trim();
}
async function financialState() {
  return [await rows('SELECT * FROM users ORDER BY id'), await rows('SELECT * FROM plan_settings ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'), await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'), await rows('SELECT * FROM income_matching_state ORDER BY user_id'),
    await rows('SELECT * FROM payout_statements ORDER BY id'),
    await rows('SELECT * FROM payout_statement_rows ORDER BY id'), await rows('SELECT * FROM bv_logs ORDER BY id'),
    await rows('SELECT * FROM weekly_payout_runs ORDER BY period_end'), await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'),
    await rows('SELECT * FROM settings ORDER BY skey')];
}
try {
  // Prove PHP and mysql2 point at the same disposable DB before the PHP
  // seeder is allowed to drop anything. A unique marker avoids relying on
  // matching database names or server hostnames alone.
  await db.query('CREATE TABLE `' + guardTable + '` (marker VARCHAR(64) NOT NULL) ENGINE=InnoDB');
  guardCreated = true;
  await db.query('INSERT INTO `' + guardTable + '` (marker) VALUES (?)',[guardValue]);
  const identity = await runPhpOk(`define('YASH_CLI',true); require ${JSON.stringify(root + '/includes/init.php')};
    if (q_val('SELECT marker FROM ${guardTable}') !== ${JSON.stringify(guardValue)}) { throw new RuntimeException('Test database connection mismatch.'); }
    echo 'matched';`);
  check(identity === 'matched','PHP and mysql2 use the same disposable database before destructive seeding');
  const setup = JSON.parse(await runPhpOk(`define('YASH_CLI',true); require ${JSON.stringify(root + '/includes/init.php')};
    require ${JSON.stringify(root + '/install/seed.php')}; seed_database(true);
    q("UPDATE users SET created_at='2020-01-01 00:00:00',self_bv=3000,kyc_status='verified',bank_name='Test Bank',bank_account_no='123456',bank_ifsc='TEST0001' WHERE id=1");
    q("UPDATE plan_settings SET updated_at=NULL WHERE id=1");
    q("INSERT INTO bv_logs (user_id,kind,bv,balance_after,note,created_at) VALUES (1,'self',3000,3000,'Migration fixture','2020-01-02 00:00:00')");
    $GLOBALS['__commission_clock']='2020-01-03 12:00:00';
    db_tx(function(){income_rules_ready(true); add_commission(1,null,'binary',2200,0,null,'Migration fixture');});
    unset($GLOBALS['__commission_clock']);
    [$mOk,$manual]=request_payout(1,600); [$gOk,$ts,$stats]=generate_payout_report();
    if (!$mOk || !$gOk || $stats['created'] !== 1) { throw new RuntimeException('Cannot create migration fixture.'); }
    echo json_encode(['manual'=>$manual,'statement'=>$stats['statement_id'],'period'=>$stats['period_end']]);`));
  // Resemble a pre-1.8.61 release: old statements and active reservations
  // remain, but the evidence and in-place regeneration tables are absent.
  const newTables = ['weekly_payout_reservation_archive','weekly_payout_regeneration_qualifications',
    'weekly_payout_regeneration_rows','weekly_payout_regenerations'];
  for (const table of ['income_first_match_evidence','weekly_payout_manual_confirmations','weekly_payout_statement_hides',...newTables,'weekly_payout_qualifications','weekly_payout_generations','weekly_payout_plan_history','weekly_payout_bv_baselines']) {
    await db.query('DROP TABLE `' + table + '`');
  }
  // A pre-1.8.64 pending bonus has a placement parent but no recorded sponsor.
  const rootUser = await one('SELECT path,depth FROM users WHERE id=1');
  const [childResult] = await db.query("INSERT INTO users (username,password,full_name,mobile,sponsor_id,placement_id,leg,path,depth,status,created_at) VALUES ('MIGRATIONCHILD','unused','Migration child','9876543210',1,1,'L','/',?,'active',NOW())", [Number(rootUser.depth) + 1]);
  const child = Number(childResult.insertId);
  await db.query('UPDATE users SET path=? WHERE id=?', [rootUser.path + child + '/', child]);
  await db.query("INSERT INTO income_matching_state (user_id,first_match_seen,first_parent_id,first_bonus_amount,first_bonus_status) VALUES (?,1,1,225,'pending_parent')", [child]);
  const before = await financialState();
  const sql = await readFile(path.join(root,'DATABASE_CHANGES.sql'),'utf8');
  await db.query(sql); // Execute the entire developer handoff, not an extracted subset.
  const count = await value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ('weekly_payout_bv_baselines','weekly_payout_plan_history','weekly_payout_generations','weekly_payout_qualifications','weekly_payout_regenerations','weekly_payout_regeneration_rows','weekly_payout_regeneration_qualifications','weekly_payout_reservation_archive','weekly_payout_statement_hides','weekly_payout_manual_confirmations')");
  check(+count === 10 && equal(await financialState(),before), 'the complete SQL handoff creates evidence, history, visibility and manual confirmation tables without rewriting existing business data');
  const noFlag = await runPhp(`$argv=['cron/weekly_payout_baseline.php']; require ${JSON.stringify(root + '/cron/weekly_payout_baseline.php')};`);
  check(noFlag.status !== 0 && +(await value('SELECT COUNT(*) FROM weekly_payout_bv_baselines')) === 0, 'the standalone capture requires explicit confirmation');
  const output = await runPhpOk(`$argv=['cron/weekly_payout_baseline.php','--capture']; require ${JSON.stringify(root + '/cron/weekly_payout_baseline.php')};`);
  const bv = await one('SELECT * FROM weekly_payout_bv_baselines WHERE user_id=1');
  const plan = await one('SELECT * FROM weekly_payout_plan_history');
  check(output.includes('No earlier Self BV qualification was inferred') && bv && +bv.self_bv === 3000
      && bv.observed_at > setup.period + ' 23:59:59', 'standalone capture uses the application clock and does not backdate a BV observation');
  check(plan && +plan.activation_bv === 3000 && plan.effective_at === plan.recorded_at
      && plan.effective_at === bv.observed_at && plan.admin_id === null, 'missing plan timestamps are recorded prospectively without fabricating an admin');
  check(equal(await financialState(),before), 'baseline capture does not touch the wallet, pending holds, reports or ledgers');
  const evidenceBefore = [await rows('SELECT * FROM weekly_payout_bv_baselines ORDER BY user_id'), await rows('SELECT * FROM weekly_payout_plan_history ORDER BY id')];
  await db.query(sql);
  await runPhpOk(`$argv=['cron/weekly_payout_baseline.php','--capture']; require ${JSON.stringify(root + '/cron/weekly_payout_baseline.php')};`);
  check(equal(await financialState(),before) && equal([await rows('SELECT * FROM weekly_payout_bv_baselines ORDER BY user_id'),
    await rows('SELECT * FROM weekly_payout_plan_history ORDER BY id')],evidenceBefore), 'repeating the complete SQL and capture is idempotent');
  // Also rehearse a direct 1.8.61 -> 1.8.62 upgrade with existing cutoff
  // evidence and an active reservation. All new history tables are empty.
  for (const table of newTables) await db.query('DROP TABLE `' + table + '`');
  await db.query(sql);
  const newCount = await value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ('weekly_payout_regenerations','weekly_payout_regeneration_rows','weekly_payout_regeneration_qualifications','weekly_payout_reservation_archive')");
  const statusColumns = await value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='weekly_payout_regeneration_rows' AND COLUMN_NAME IN ('payout_status_at_regen','payout_paid_at_regen','payout_processed_by_regen','payout_reason_at_regen')");
  check(+newCount === 4 && +statusColumns === 4 && equal(await financialState(),before)
      && equal([await rows('SELECT * FROM weekly_payout_bv_baselines ORDER BY user_id'),
        await rows('SELECT * FROM weekly_payout_plan_history ORDER BY id')],evidenceBefore),
    'upgrading an existing 1.8.61 installation adds the complete audit schema without changing evidence, reservations or payments');
  // A direct 1.8.62 -> 1.8.63 upgrade adds only the new visibility ledger.
  await db.query('DROP TABLE weekly_payout_statement_hides');
  await db.query(sql);
  const hideSchema = await one("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='weekly_payout_statement_hides'");
  const hideUnique = await value("SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='weekly_payout_statement_hides' AND INDEX_NAME='uq_weekly_hide_active' AND NON_UNIQUE=0");
  check(hideSchema && hideSchema.ENGINE === 'InnoDB' && +hideUnique === 1
      && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides')) === 0
      && equal(await financialState(),before) && equal([await rows('SELECT * FROM weekly_payout_bv_baselines ORDER BY user_id'),
        await rows('SELECT * FROM weekly_payout_plan_history ORDER BY id')],evidenceBefore),
    'direct 1.8.62 upgrade adds a transactional, unique visibility ledger without changing financial records or evidence');
  await db.query(sql);
  check(equal(await financialState(),before) && +(await value('SELECT COUNT(*) FROM weekly_payout_statement_hides')) === 0,
    'repeating the 1.8.63 handoff is idempotent');
  // Direct 1.8.63 -> 1.8.64: only the additive first-match evidence table is new.
  await db.query('DROP TABLE income_first_match_evidence');
  await db.query(sql);
  const firstSchema = await one("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='income_first_match_evidence'");
  check(firstSchema && firstSchema.ENGINE === 'InnoDB' && +(await value('SELECT COUNT(*) FROM income_first_match_evidence')) === 0
      && (await one('SELECT first_bonus_status FROM income_matching_state WHERE user_id=?', [child])).first_bonus_status === 'pending_parent'
      && equal(await financialState(),before),
    'direct 1.8.63 upgrade creates empty transactional evidence without changing legacy pending or financial records');
  const compatible = await runPhpOk(`define('YASH_CLI',true); require ${JSON.stringify(root + '/includes/init.php')};
    income_first_match_storage_ready(); echo 'compatible';`);
  check(compatible === 'compatible', 'the SQL handoff creates evidence columns accepted by live income processing');
  await db.query(sql);
  check(+(await value('SELECT COUNT(*) FROM income_first_match_evidence')) === 0 && equal(await financialState(),before),
    'repeating the 1.8.64 handoff never fabricates evidence or changes income records');
  // Direct 1.8.67 -> 1.8.68 must add only an empty manual-payment audit table.
  await db.query('DROP TABLE weekly_payout_manual_confirmations');
  await db.query(sql);
  const manualSchema = await one("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='weekly_payout_manual_confirmations'");
  const manualUnique = await value("SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='weekly_payout_manual_confirmations' AND INDEX_NAME='uq_weekly_manual_payout' AND NON_UNIQUE=0");
  const manualPrior = await value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='weekly_payout_manual_confirmations' AND COLUMN_NAME='prior_state_json'");
  check(manualSchema && manualSchema.ENGINE === 'InnoDB' && +manualUnique === 1 && +manualPrior === 1
      && +(await value('SELECT COUNT(*) FROM weekly_payout_manual_confirmations')) === 0 && equal(await financialState(),before),
    'direct 1.8.67 upgrade adds an empty transactional manual audit without changing payouts or wallets');
  await db.query(sql);
  check(+(await value('SELECT COUNT(*) FROM weekly_payout_manual_confirmations')) === 0 && equal(await financialState(),before),
    'repeating the 1.8.68 handoff does not record any payments');
  const processed = JSON.parse(await runPhpOk(`define('YASH_CLI',true); require ${JSON.stringify(root + '/includes/init.php')};
    $paid=process_weekly_payout_report(${+setup.statement},'paid',1);
    $revision=regenerate_weekly_payout_report(${+setup.statement},1);
    $manual=process_payout(${+setup.manual},'paid',1);
    echo json_encode([$paid,$revision,$manual]);`));
  check(processed[0][0] && processed[1][0] && processed[1][2].statement_id === setup.statement
      && processed[1][2].created === 0 && processed[2][0],
    'existing weekly and legacy-held payouts remain payable; regeneration retains the statement ID without duplicating income');
  check(+(await value('SELECT wallet_balance FROM users WHERE id=1')) === 0
      && +(await value('SELECT total_withdrawn FROM users WHERE id=1')) === 2200
      && +(await value("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=1 AND ref_type='payout' AND type='debit'")) === 2,
    'migration, settlement and regeneration preserve one debit per original request');
  check(+(await value('SELECT COUNT(*) FROM payouts WHERE status=\'paid\'')) === 2
      && +(await value('SELECT COUNT(*) FROM payout_statements WHERE id=?',[setup.statement])) === 1
      && +(await value('SELECT COUNT(*) FROM payout_statements')) === 1
      && +(await value('SELECT COUNT(*) FROM weekly_payout_regenerations WHERE statement_id=?',[setup.statement])) === 1
      && +(await value("SELECT COUNT(*) FROM weekly_payout_reservation_archive WHERE statement_id=? AND status='paid'",[setup.statement])) === 1,
    'paid records, the single statement and in-place audit remain intact');
  console.log(`OK: standalone weekly payout migration (${checks} checks)`);
} finally {
  if (guardCreated) await db.query('DROP TABLE `' + guardTable + '`');
  await db.end();
}
