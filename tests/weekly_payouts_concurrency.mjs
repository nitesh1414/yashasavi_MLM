/*
 * Destructive, concurrent integration tests; Node.js + PHP CLI + PDO MySQL.
 * ONLY a disposable DB named yash_test_* may be used:
 *   YASH_TEST_DB=yash_test_weekly YASH_TEST_ALLOW_RESET=1 node tests/weekly_payouts_concurrency.mjs
 * PHP_BIN may be set to a PHP executable. Every reset drops and reseeds tables.
 */
import { spawn } from 'node:child_process';
import { access, mkdtemp, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const name = process.env.YASH_TEST_DB || '';
if (!/^yash_test_[a-z0-9_]+$/.test(name) || process.env.YASH_TEST_ALLOW_RESET !== '1') {
  throw new Error('Refusing to run: select a disposable yash_test_* DB and set YASH_TEST_ALLOW_RESET=1.');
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
async function json(code) { return JSON.parse(await run(`echo json_encode(${code});`)); }
let checks = 0;
function check(condition, message) {
  if (!condition) { throw new Error('FAIL: ' + message); }
  checks++; console.log('PASS: ' + message);
}
async function reset() {
  await run(`require ${quote(root + '/install/seed.php')}; seed_database(true);
    q("UPDATE users SET created_at='2020-01-01 00:00:00',self_bv=3000,kyc_status='verified',bank_name='Race Bank',bank_account_no='123456',bank_ifsc='TEST0001' WHERE id=1");
    q("INSERT INTO bv_logs (user_id,kind,bv,balance_after,note,created_at) VALUES (1,'self',3000,3000,'Dated concurrency fixture','2020-01-02 00:00:00')");
    $GLOBALS['__commission_clock']=date('Y-m-d H:i:s', strtotime('-21 days'));
    db_tx(function(){income_rules_ready(true); add_commission(1,null,'binary',1000,0,null,'Old test income');});
    unset($GLOBALS['__commission_clock']);`);
}
async function state() {
  return json(`q_row("SELECT wallet_balance,total_earned,total_withdrawn,kyc_status,bank_account_no,
    (SELECT COUNT(*) FROM payout_statements) statements,
    (SELECT COUNT(*) FROM payouts) payouts,
    (SELECT COUNT(*) FROM payouts WHERE status='paid') paid,
    (SELECT COUNT(*) FROM payouts WHERE status='rejected') rejected,
    (SELECT COALESCE(SUM(amount),0) FROM weekly_payout_reservations WHERE status='reserved') reserved,
    (SELECT COUNT(*) FROM weekly_payout_reservations WHERE status='released') released,
    (SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit') payout_debits,
    (SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='refund') refunds,
    (SELECT COUNT(*) FROM income_recalc_runs) recalc_runs
    FROM users WHERE id=1")`);
}

// Hold the first writer's transaction open while the second writer tries to
// act. This verifies both lock orderings rather than relying on timing alone.
async function concurrentWithHeldTransaction(firstCode, secondExpression) {
  const dir = await mkdtemp(path.join(os.tmpdir(), 'yash-weekly-race-'));
  const ready = path.join(dir, 'ready');
  const started = path.join(dir, 'started');
  const release = path.join(dir, 'release');
  const first = run(`db_tx(function() {
    ${firstCode}
    if (file_put_contents(${quote(ready)}, 'ready') === false) { throw new RuntimeException('Cannot signal lock'); }
    $deadline = microtime(true) + 20;
    while (!is_file(${quote(release)})) {
      if (microtime(true) > $deadline) { throw new RuntimeException('Lock test timed out'); }
      clearstatcache(true, ${quote(release)}); usleep(20000);
    }
  });`);
  let second;
  try {
    const waitForMarker = async (file, message) => {
      for (let i = 0; i < 400; i++) {
        try { await access(file); return; } catch { await delay(25); }
      }
      throw new Error(message);
    };
    await Promise.race([waitForMarker(ready, 'First transaction never acquired its lock'),
      first.then(() => { throw new Error('First transaction exited early'); })]);
    let completed = false;
    second = run(`if (file_put_contents(${quote(started)}, 'started') === false) { throw new RuntimeException('Cannot signal contender'); }
      echo json_encode(${secondExpression});`).then(JSON.parse);
    second.then(() => { completed = true; }, () => { completed = true; });
    await Promise.race([waitForMarker(started, 'Contending writer did not start'), second.then(() => {}, error => { throw error; })]);
    await delay(1500);
    const wasBlocked = !completed;
    await writeFile(release, 'release');
    const [, result] = await Promise.all([first, second]);
    return { wasBlocked, result };
  } finally {
    await writeFile(release, 'release').catch(() => {});
    await first.catch(() => {});
    if (second) { await second.catch(() => {}); }
    await rm(dir, { recursive: true, force: true });
  }
}

try {
  await reset();
  let generated = await Promise.all(Array.from({ length: 4 }, () => json('generate_payout_report()')));
  let s = await state();
  check(generated.filter(x => x[2].outcome === 'created').length === 1 && +s.statements === 1 && +s.payouts === 1 && +s.reserved === 1000 && +s.wallet_balance === 1000,
    'simultaneous scheduler invocations create one report and one reservation without a wallet debit');
  const statement = generated.find(x => x[2].outcome === 'created')[2].statement_id;
  const paid = await Promise.all(Array.from({ length: 4 }, () => json(`process_weekly_payout_report(${statement},'paid',1)`)));
  s = await state();
  check(paid.filter(x => x[0]).length === 1 && +s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0 && +s.total_withdrawn === 1000 && +s.total_earned === 1000,
    'simultaneous Paid actions settle and debit exactly once');

  await reset();
  const genVsSpend = await Promise.all([
    json('generate_payout_report()'), json("debit_wallet(1,800,'purchase',null,'Concurrent purchase')")
  ]);
  s = await state();
  check((+s.reserved === 1000 && +s.wallet_balance === 1000 && genVsSpend[1] === null)
      || (+s.reserved === 0 && +s.wallet_balance === 200 && +genVsSpend[1] === 200),
    'generation and a competing wallet purchase cannot both spend the same funds');

  await reset();
  const genVsRequest = await Promise.all([json('generate_payout_report()'), json('request_payout(1,600)')]);
  s = await state();
  check((+s.reserved === 1000 && +s.wallet_balance === 1000 && !genVsRequest[1][0])
      || (+s.reserved === 0 && +s.wallet_balance === 400 && genVsRequest[1][0]),
    'generation and a competing manual withdrawal cannot hold the same earnings twice');

  await reset();
  await run("db_tx(function(){income_rules_ready(true); credit_wallet(1,200,'admin',null,'Extra available funds');});");
  const ready = await json('generate_payout_report()');
  const id = ready[2].statement_id;
  const settlement = await Promise.all([
    json(`process_weekly_payout_report(${id},'paid',1)`),
    json("debit_wallet(1,200,'purchase',null,'Concurrent purchase A')"),
    json("debit_wallet(1,200,'purchase',null,'Concurrent purchase B')")
  ]);
  s = await state();
  check(settlement[0][0] && settlement.slice(1).filter(x => x !== null).length === 1
      && +s.wallet_balance === 0 && +s.payout_debits === 1 && +s.total_withdrawn === 1000,
    'Paid and concurrent purchases use the reservation and the one available amount at most once');

  await reset();
  const ready2 = await json('generate_payout_report()');
  const id2 = ready2[2].statement_id;
  await Promise.all([json(`process_weekly_payout_report(${id2},'paid',1)`), json(`process_weekly_payout_report(${id2},'in_process',1)`)]);
  s = await state();
  check(+s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0,
    'a concurrent In Process transition cannot reverse or duplicate a paid batch');

  await reset();
  const hash = await run(`require ${quote(root + '/includes/income_recalculation.php')}; echo income_preview_reconciliation()['hash'];`);
  const recalc = await Promise.all([
    json('generate_payout_report()'),
    run(`require ${quote(root + '/includes/income_recalculation.php')}; try {echo json_encode(['ok'=>income_apply_reconciliation('${hash}',1)]);} catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}`)
  ]);
  s = await state();
  const recalcResult = JSON.parse(recalc[1]);
  check((+s.wallet_balance === 0 && +s.reserved === 0 && +s.recalc_runs === 1 && recalcResult.ok)
      || (+s.wallet_balance === 1000 && +s.reserved === 1000 && +s.recalc_runs === 0 && (recalcResult.error || '').includes('changed since')),
    'generation and reconciliation serialize or reject a stale preview without spending reserved funds');

  await reset();
  const manual = await json('request_payout(1,600)');
  await Promise.all([json('generate_payout_report()'), json(`process_payout(${manual[1]},'reject',1)`) ]);
  s = await state();
  check(+s.wallet_balance === 1000 && +s.refunds === 1 && (+s.reserved === 0 || +s.reserved === 1000),
    'legacy refund and report generation serialize without duplicate refunds or over-reservation');

  await reset();
  const ready3 = await json('generate_payout_report()');
  const id3 = ready3[2].statement_id;
  await Promise.all([json(`process_weekly_payout_report(${id3},'paid',1)`), json(`process_weekly_payout_report(${id3},'release',1)`)]);
  s = await state();
  check((+s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0 && +s.released === 0)
      || (+s.rejected === 1 && +s.released === 1 && +s.payout_debits === 0 && +s.wallet_balance === 1000),
    'concurrent Paid and release produce either one payment or one unpaid release, never both');

  await reset();
  const kycReport = await json('generate_payout_report()');
  const kycRace = await concurrentWithHeldTransaction(
    `require ${quote(root + '/includes/kyc.php')}; kyc_replace_documents(1,'kyc/new.png',null);`,
    `process_weekly_payout_report(${kycReport[2].statement_id},'paid',1)`);
  s = await state();
  check(kycRace.wasBlocked && kycRace.result[0] && s.kyc_status === 'pending' && +s.released === 1
      && +s.paid === 0 && +s.payout_debits === 0 && +s.wallet_balance === 1000,
    'settlement waits for a concurrent KYC re-upload and releases the now-unverified payout unpaid');

  await reset();
  const bankReport = await json('generate_payout_report()');
  const bankRace = await concurrentWithHeldTransaction(
    `q("UPDATE users SET bank_account_no='999999' WHERE id=1");`,
    `process_weekly_payout_report(${bankReport[2].statement_id},'paid',1)`);
  s = await state();
  check(bankRace.wasBlocked && bankRace.result[0] && s.bank_account_no === '999999' && +s.released === 1
      && +s.paid === 0 && +s.payout_debits === 0 && +s.wallet_balance === 1000,
    'settlement waits for a concurrent bank edit and releases changed bank details unpaid');

  await reset();
  const paidFirstReport = await json('generate_payout_report()');
  const paidFirstRace = await concurrentWithHeldTransaction(
    `$settled=process_weekly_payout_report(${paidFirstReport[2].statement_id},'paid',1); if (!$settled[0]) { throw new RuntimeException($settled[1]); }`,
    `q("UPDATE users SET bank_account_no='999999' WHERE id=1")->rowCount()`);
  s = await state();
  const paidBank = await json(`q_val("SELECT bank_account_no FROM payouts WHERE status='paid'")`);
  check(paidFirstRace.wasBlocked && +paidFirstRace.result === 1 && paidBank === '123456' && s.bank_account_no === '999999'
      && +s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0,
    'a bank edit waits for an already-settling report; the paid snapshot and one debit remain consistent');

  await reset();
  const displayReport = await json('generate_payout_report()');
  const displayRace = await concurrentWithHeldTransaction(
    `$settled=process_weekly_payout_report(${displayReport[2].statement_id},'paid',1); if (!$settled[0]) { throw new RuntimeException($settled[1]); }`,
    'weekly_wallet_snapshot(1)');
  s = await state();
  check(!displayRace.wasBlocked && +displayRace.result.wallet_balance === 1000 && +displayRace.result.reserved === 1000
      && +displayRace.result.available === 0 && +displayRace.result.total_withdrawn === 0
      && +s.wallet_balance === 0 && +s.reserved === 0 && +s.total_withdrawn === 1000,
    'a dashboard read during settlement sees one consistent wallet/reservation snapshot');

  await reset();
  const genKycRace = await concurrentWithHeldTransaction(
    `require ${quote(root + '/includes/kyc.php')}; kyc_replace_documents(1,'kyc/new.png',null);`,
    'generate_payout_report()');
  s = await state();
  check(genKycRace.wasBlocked && genKycRace.result[2].blocked === 1 && s.kyc_status === 'pending'
      && +s.payouts === 0 && +s.reserved === 0 && +s.wallet_balance === 1000,
    'generation waits for a KYC re-upload and lists the unverified member unpaid');

  await reset();
  const genBankRace = await concurrentWithHeldTransaction(
    `q("UPDATE users SET bank_account_no='999999' WHERE id=1");`,
    'generate_payout_report()');
  s = await state();
  const snapshotBank = await json(`q_val("SELECT bank_account_no FROM payouts LIMIT 1")`);
  check(genBankRace.wasBlocked && genBankRace.result[2].created === 1 && snapshotBank === '999999'
      && +s.reserved === 1000 && +s.wallet_balance === 1000,
    'generation waits for a bank edit and snapshots the committed bank details');

  await reset();
  await run(`q("UPDATE users SET kyc_status='pending' WHERE id=1");`);
  const snapshot = await run(`require ${quote(root + '/includes/kyc.php')}; echo kyc_review_snapshot(q_row('SELECT * FROM users WHERE id=1'));`);
  const staleReview = await concurrentWithHeldTransaction(
    `require ${quote(root + '/includes/kyc.php')}; kyc_replace_documents(1,'kyc/new.png',null);`,
    `(function(){require ${quote(root + '/includes/kyc.php')}; try {kyc_review_decide(1,'kyc_verify',${quote(snapshot)}); return ['ok'=>true];} catch (RuntimeException $e) {return ['error'=>$e->getMessage()];}})()`);
  s = await state();
  check(staleReview.wasBlocked && (staleReview.result.error || '').includes('changed since') && s.kyc_status === 'pending',
    'a concurrent upload invalidates an old admin verification instead of approving unseen documents');

  await reset();
  await run(`q("UPDATE users SET kyc_status='pending' WHERE id=1");`);
  const reviewFirstSnapshot = await run(`require ${quote(root + '/includes/kyc.php')}; echo kyc_review_snapshot(q_row('SELECT * FROM users WHERE id=1'));`);
  const reviewFirst = await concurrentWithHeldTransaction(
    `require ${quote(root + '/includes/kyc.php')}; kyc_review_decide(1,'kyc_verify',${quote(reviewFirstSnapshot)});`,
    `(function(){require ${quote(root + '/includes/kyc.php')}; return kyc_replace_documents(1,'kyc/new.png',null);})()`);
  s = await state();
  check(reviewFirst.wasBlocked && s.kyc_status === 'pending',
    'an upload following a concurrent admin verification returns KYC to pending');
  await reset();
  const original = await json('generate_payout_report()');
  const originalId = original[2].statement_id;
  const revisions = await Promise.all(Array.from({ length: 4 }, () => json(`regenerate_weekly_payout_report(${originalId},1,0)`)));
  s = await state();
  check(revisions.filter(x => x[0]).length === 1 && +s.statements === 1 && +s.payouts === 2
      && +s.rejected === 1 && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0 && +s.refunds === 0,
    'simultaneous regeneration updates one statement once and creates one replacement reservation');
  const revision = revisions.find(x => x[0])[2];
  check(revision.statement_id === originalId && revision.generation_token > 0,
    'concurrent regeneration keeps the statement ID and issues a fresh generation token');
  const oldVsNew = await Promise.all([
    json(`process_weekly_payout_report(${originalId},'paid',1,0)`),
    json(`process_weekly_payout_report(${originalId},'paid',1,${revision.generation_token})`)
  ]);
  s = await state();
  check(!oldVsNew[0][0] && oldVsNew[1][0] && +s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0,
    'a stale payment form cannot race the refreshed statement into a second payment');

  await reset();
  const paidRaceSource = await json('generate_payout_report()');
  const paidRaceId = paidRaceSource[2].statement_id;
  const [regenRace, paymentRace] = await Promise.all([
    json(`regenerate_weekly_payout_report(${paidRaceId},1)`),
    json(`process_weekly_payout_report(${paidRaceId},'paid',1)`)
  ]);
  s = await state();
  check(regenRace[0] && regenRace[2].statement_id === paidRaceId && +s.statements === 1 && +s.payout_debits <= 1 && +s.refunds === 0
      && ((paymentRace[0] && +s.paid === 1 && +s.reserved === 0 && +s.wallet_balance === 0)
        || (!paymentRace[0] && +s.paid === 0 && +s.reserved === 1000 && +s.wallet_balance === 1000)),
    'concurrent Paid and in-place regeneration serialize into either the original payment or one unpaid replacement');

  await reset();
  const processRaceSource = await json('generate_payout_report()');
  const processRaceId = processRaceSource[2].statement_id;
  const [regenProcessRace, inProcessRace] = await Promise.all([
    json(`regenerate_weekly_payout_report(${processRaceId},1,0)`),
    json(`process_weekly_payout_report(${processRaceId},'in_process',1,0)`)
  ]);
  s = await state();
  const processRun = await json(`q_row('SELECT status FROM weekly_payout_runs WHERE statement_id=${processRaceId}')`);
  check(+s.statements === 1 && +s.reserved === 1000 && +s.payout_debits === 0 && +s.refunds === 0
      && ((regenProcessRace[0] && !inProcessRace[0] && processRun.status === 'unpaid')
        || (!regenProcessRace[0] && inProcessRace[0] && processRun.status === 'in_process')),
    'In Process and regeneration cannot both act on different contents of the same statement');

  await reset();
  const releaseRaceSource = await json('generate_payout_report()');
  const releaseRaceId = releaseRaceSource[2].statement_id;
  const [regenReleaseRace, releaseRace] = await Promise.all([
    json(`regenerate_weekly_payout_report(${releaseRaceId},1,0)`),
    json(`process_weekly_payout_report(${releaseRaceId},'release',1,0)`)
  ]);
  s = await state();
  check(regenReleaseRace[0] && regenReleaseRace[2].statement_id === releaseRaceId && +s.statements === 1
      && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0 && +s.refunds === 0,
    'release and regeneration cannot release a freshly replaced reservation or create a refund');

  await reset();
  const regenKycSource = await json('generate_payout_report()');
  const regenKyc = await concurrentWithHeldTransaction(
    `require ${quote(root + '/includes/kyc.php')}; kyc_replace_documents(1,'kyc/new.png',null);`,
    `regenerate_weekly_payout_report(${regenKycSource[2].statement_id},1)`);
  s = await state();
  check(regenKyc.wasBlocked && regenKyc.result[0] && regenKyc.result[2].blocked === 1
      && +s.reserved === 0 && +s.wallet_balance === 1000 && +s.refunds === 0 && +s.payout_debits === 0,
    'regeneration waits for a KYC edit and releases the old hold without reserving an unverified replacement');

  await reset();
  const spendSource = await json('generate_payout_report()');
  const [replace, spend] = await Promise.all([
    json(`regenerate_weekly_payout_report(${spendSource[2].statement_id},1)`),
    json("debit_wallet(1,1000,'purchase',null,'Concurrent regeneration purchase')")
  ]);
  s = await state();
  check(replace[0] && spend === null && +s.reserved === 1000 && +s.wallet_balance === 1000,
    'atomic regeneration never exposes a gap in which another operation can spend the reservation');

  await reset();
  const hideSource = await json('generate_payout_report()');
  const hideId = hideSource[2].statement_id;
  const hideToken = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${hideId}))`);
  const hides = await Promise.all(Array.from({length:4}, () => json(`weekly_payout_hide_statement(${hideId},1,${quote(hideToken)})`)));
  const hideEvent = hides.find(result => result[0])?.[2];
  s = await state();
  check(hides.filter(result => result[0]).length === 1 && hideEvent
      && +(await json(`q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=${hideId} AND active_hide=1')`)) === 1
      && +s.statements === 1 && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0 && +s.refunds === 0,
    'simultaneous hides create one audit event and leave the statement and all reserved funds untouched');
  const restores = await Promise.all(Array.from({length:4}, () => json(`weekly_payout_restore_statement(${hideId},1,${hideEvent})`)));
  check(restores.filter(result => result[0]).length === 1
      && +(await json(`q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=${hideId} AND active_hide IS NULL')`)) === 1,
    'simultaneous restores complete once and preserve the original hide event');

  await reset();
  const hideFirst = await json('generate_payout_report()');
  const hideFirstId = hideFirst[2].statement_id;
  const hideFirstToken = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${hideFirstId}))`);
  const hideThenRegen = await concurrentWithHeldTransaction(
    `$hide=weekly_payout_hide_statement(${hideFirstId},1,${quote(hideFirstToken)}); if (!$hide[0]) { throw new RuntimeException($hide[1]); }`,
    `regenerate_weekly_payout_report(${hideFirstId},1,0,'0:0')`);
  s = await state();
  check(hideThenRegen.wasBlocked && !hideThenRegen.result[0] && hideThenRegen.result[1].includes('visibility changed')
      && +s.statements === 1 && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0 && +s.refunds === 0,
    'regeneration waits for a concurrent hide and rejects the pre-hide form without a release or new reservation');

  await reset();
  const regenFirst = await json('generate_payout_report()');
  const regenFirstId = regenFirst[2].statement_id;
  const regenFirstToken = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${regenFirstId}))`);
  const regenThenHide = await concurrentWithHeldTransaction(
    `$regen=regenerate_weekly_payout_report(${regenFirstId},1,0); if (!$regen[0]) { throw new RuntimeException($regen[1]); }`,
    `weekly_payout_hide_statement(${regenFirstId},1,${quote(regenFirstToken)})`);
  s = await state();
  check(regenThenHide.wasBlocked && !regenThenHide.result[0] && regenThenHide.result[1].includes('dependencies changed')
      && +(await json(`q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=${regenFirstId}')`)) === 0
      && +s.statements === 1 && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0 && +s.refunds === 0,
    'hide waits for a concurrent regeneration and rejects its outdated dependency review');

  await reset();
  const hideBeforePaid = await json('generate_payout_report()');
  const hideBeforePaidId = hideBeforePaid[2].statement_id;
  const hideBeforePaidToken = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${hideBeforePaidId}))`);
  const hideThenPaid = await concurrentWithHeldTransaction(
    `$hide=weekly_payout_hide_statement(${hideBeforePaidId},1,${quote(hideBeforePaidToken)}); if (!$hide[0]) { throw new RuntimeException($hide[1]); }`,
    `process_weekly_payout_report(${hideBeforePaidId},'paid',1,0,'0:0')`);
  s = await state();
  check(hideThenPaid.wasBlocked && !hideThenPaid.result[0] && hideThenPaid.result[1].includes('visibility changed')
      && +s.reserved === 1000 && +s.paid === 0 && +s.payout_debits === 0 && +s.wallet_balance === 1000,
    'a pre-hide Paid form waits and is rejected after the hide commits');

  await reset();
  const paidBeforeHide = await json('generate_payout_report()');
  const paidBeforeHideId = paidBeforeHide[2].statement_id;
  const paidBeforeHideToken = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${paidBeforeHideId}))`);
  const paidThenHide = await concurrentWithHeldTransaction(
    `$paid=process_weekly_payout_report(${paidBeforeHideId},'paid',1); if (!$paid[0]) { throw new RuntimeException($paid[1]); }`,
    `weekly_payout_hide_statement(${paidBeforeHideId},1,${quote(paidBeforeHideToken)})`);
  s = await state();
  check(paidThenHide.wasBlocked && !paidThenHide.result[0] && paidThenHide.result[1].includes('dependencies changed')
      && +(await json(`q_val('SELECT COUNT(*) FROM weekly_payout_statement_hides WHERE statement_id=${paidBeforeHideId}')`)) === 0
      && +s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0 && +s.refunds === 0,
    'hide waits for concurrent payment and requires a new review of the paid dependencies');

  await reset();
  const schedulerSource = await json('generate_payout_report()');
  const schedulerId = schedulerSource[2].statement_id;
  const schedulerToken = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${schedulerId}))`);
  const hideThenScheduler = await concurrentWithHeldTransaction(
    `$hide=weekly_payout_hide_statement(${schedulerId},1,${quote(schedulerToken)}); if (!$hide[0]) { throw new RuntimeException($hide[1]); }`,
    'generate_payout_report()');
  s = await state();
  check(hideThenScheduler.wasBlocked && hideThenScheduler.result[0] && hideThenScheduler.result[2].outcome === 'existing'
      && hideThenScheduler.result[2].statement_id === schedulerId && +s.statements === 1 && +s.payouts === 1
      && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0,
    'scheduler waits for hiding and continues to treat the existing hidden week as closed');

  await reset();
  const manualSource = await json('generate_payout_report()');
  const manualId = manualSource[2].statement_id;
  const manualToken = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${manualId}),'unpaid')`);
  const manualRuns = await Promise.all(Array.from({length:4}, () => json(`confirm_weekly_manual_payments(${manualId},1,0,'0:0',${quote(manualToken)})`)));
  s = await state();
  check(manualRuns.filter(result => result[0]).length === 1 && +s.paid === 1 && +s.payout_debits === 1
      && +s.wallet_balance === 0 && +s.total_withdrawn === 1000
      && +(await json('q_val("SELECT COUNT(*) FROM weekly_payout_manual_confirmations")')) === 1,
    'simultaneous manual confirmations record and debit a member exactly once');

  await reset();
  await run("q(\"UPDATE users SET kyc_status='pending' WHERE id=1\");");
  const manualSpendSource = await json('generate_payout_report()');
  const manualSpendId = manualSpendSource[2].statement_id;
  const manualSpendToken = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${manualSpendId}),'unpaid')`);
  const [manualSpend, purchase] = await Promise.all([
    json(`confirm_weekly_manual_payments(${manualSpendId},1,0,'0:0',${quote(manualSpendToken)})`),
    json("debit_wallet(1,600,'purchase',null,'Concurrent manual payment purchase')")
  ]);
  s = await state();
  check((manualSpend[0] && purchase === null && +s.wallet_balance === 0 && +s.paid === 1 && +s.payout_debits === 1)
      || (!manualSpend[0] && +purchase === 400 && +s.wallet_balance === 400 && +s.paid === 0 && +s.payout_debits === 0),
    'manual confirmation and a purchase cannot spend the same previously unreserved funds');

  await reset();
  await run("q(\"UPDATE users SET kyc_status='pending' WHERE id=1\");");
  const previewSource = await json('generate_payout_report()');
  const previewId = previewSource[2].statement_id;
  const previewToken = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${previewId}),'unpaid')`);
  const previewThenPurchase = await concurrentWithHeldTransaction(
    `$ready=confirm_weekly_manual_payments(${previewId},1,0,'0:0',${quote(previewToken)},true); if (!$ready[0]) { throw new RuntimeException($ready[1]); }`,
    "debit_wallet(1,600,'purchase',null,'After funding preview')");
  const afterPreviewPayment = await json(`confirm_weekly_manual_payments(${previewId},1,0,'0:0',${quote(previewToken)})`);
  s = await state();
  check(previewThenPurchase.wasBlocked && +previewThenPurchase.result === 400 && !afterPreviewPayment[0]
      && afterPreviewPayment[1].includes('wallet funds') && +s.wallet_balance === 400 && +s.payouts === 0
      && +s.paid === 0 && +s.payout_debits === 0
      && +(await json('q_val("SELECT COUNT(*) FROM weekly_payout_manual_confirmations")')) === 0,
    'funding preview creates no hold; a later purchase is rechecked and blocks the whole manual batch');

  await reset();
  const regenBeforeManual = await json('generate_payout_report()');
  const regenManualId = regenBeforeManual[2].statement_id;
  const oldManualToken = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${regenManualId}),'unpaid')`);
  const regenThenManual = await concurrentWithHeldTransaction(
    `$regen=regenerate_weekly_payout_report(${regenManualId},1,0); if (!$regen[0]) { throw new RuntimeException($regen[1]); }`,
    `confirm_weekly_manual_payments(${regenManualId},1,0,'0:0',${quote(oldManualToken)})`);
  s = await state();
  check(regenThenManual.wasBlocked && !regenThenManual.result[0] && regenThenManual.result[1].includes('statement changed')
      && +s.reserved === 1000 && +s.wallet_balance === 1000 && +s.payout_debits === 0,
    'a manual form waits for regeneration and cannot pay the replacement generation');

  await reset();
  const manualBeforeRegen = await json('generate_payout_report()');
  const manualRegenId = manualBeforeRegen[2].statement_id;
  const manualRegenToken = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${manualRegenId}),'unpaid')`);
  const manualThenRegen = await concurrentWithHeldTransaction(
    `$paid=confirm_weekly_manual_payments(${manualRegenId},1,0,'0:0',${quote(manualRegenToken)}); if (!$paid[0]) { throw new RuntimeException($paid[1]); }`,
    `regenerate_weekly_payout_report(${manualRegenId},1,0,'0:0')`);
  s = await state();
  check(manualThenRegen.wasBlocked && manualThenRegen.result[0] && manualThenRegen.result[2].created === 0
      && +s.paid === 1 && +s.wallet_balance === 0 && +s.payout_debits === 1
      && +(await json('q_val("SELECT COUNT(*) FROM weekly_payout_manual_confirmations")')) === 1,
    'regeneration waits for manual confirmation and preserves its one debit and audit');

  await reset();
  const manualBeforeHide = await json('generate_payout_report()');
  const manualHideId = manualBeforeHide[2].statement_id;
  const manualHideToken = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${manualHideId}),'unpaid')`);
  const manualHideReview = await json(`weekly_payout_visibility_token(weekly_payout_visibility_preview(${manualHideId}))`);
  const manualThenHide = await concurrentWithHeldTransaction(
    `$paid=confirm_weekly_manual_payments(${manualHideId},1,0,'0:0',${quote(manualHideToken)}); if (!$paid[0]) { throw new RuntimeException($paid[1]); }`,
    `weekly_payout_hide_statement(${manualHideId},1,${quote(manualHideReview)})`);
  s = await state();
  check(manualThenHide.wasBlocked && !manualThenHide.result[0] && manualThenHide.result[1].includes('dependencies changed')
      && +s.paid === 1 && +s.payout_debits === 1 && +s.wallet_balance === 0,
    'a hide review waits for manual payment and rejects its stale dependency token');

  // Legacy requests are already debited and may still be processed
  // individually. Force both lock orders against the new batch action.
  const makeLegacy = async () => json(`(function(){
    [$ok,$pid]=request_payout(1,600); if (!$ok) { throw new RuntimeException('legacy fixture request failed'); }
    q("INSERT INTO payout_statements (run_ts,period_date,created_at) VALUES (?,?,?)",[now(),weekly_latest_completed_saturday(),now()]);
    $sid=(int)db()->lastInsertId();
    q("INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,gross,tds,admin_charge,net,payout_done,payout_id)
       SELECT ?,1,'YSH100001','Legacy race','9876543210',bank_name,bank_account_no,bank_ifsc,bank_holder,amount,tds_amount,admin_charge,net_amount,1,id FROM payouts WHERE id=?",[$sid,$pid]);
    return ['sid'=>$sid,'pid'=>$pid];
  })()`);
  await reset();
  const legacyPaidFirst = await makeLegacy();
  const legacyToken1 = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${legacyPaidFirst.sid}),null)`);
  const legacyThenReject = await concurrentWithHeldTransaction(
    `$paid=confirm_weekly_manual_payments(${legacyPaidFirst.sid},1,0,'0:0',${quote(legacyToken1)}); if (!$paid[0]) { throw new RuntimeException($paid[1]); }`,
    `process_payout(${legacyPaidFirst.pid},'reject',1)`);
  s = await state();
  check(legacyThenReject.wasBlocked && !legacyThenReject.result[0] && +s.paid === 1
      && +s.wallet_balance === 400 && +s.total_withdrawn === 600 && +s.payout_debits === 1 && +s.refunds === 0,
    'legacy rejection waits for manual confirmation and cannot refund or re-debit a paid hold');

  await reset();
  const legacyRejectedFirst = await makeLegacy();
  const legacyToken2 = await json(`weekly_manual_payment_token(weekly_manual_payment_rows(${legacyRejectedFirst.sid}),null)`);
  const rejectThenLegacy = await concurrentWithHeldTransaction(
    `$rejected=process_payout(${legacyRejectedFirst.pid},'reject',1); if (!$rejected[0]) { throw new RuntimeException($rejected[1]); }`,
    `confirm_weekly_manual_payments(${legacyRejectedFirst.sid},1,0,'0:0',${quote(legacyToken2)})`);
  s = await state();
  check(rejectThenLegacy.wasBlocked && !rejectThenLegacy.result[0] && rejectThenLegacy.result[1].includes('statuses changed')
      && +s.rejected === 1 && +s.wallet_balance === 1000 && +s.total_withdrawn === 0 && +s.payout_debits === 1 && +s.refunds === 1,
    'manual confirmation waits for a legacy refund and rejects the stale reviewed state');

  console.log(`OK: ${checks} concurrent scenarios`);
} catch (err) {
  console.error(err.stack || err);
  process.exitCode = 1;
}
