/*
 * DESTRUCTIVE manual weekly payout browser rehearsal. Use only a freshly
 * seeded disposable yash_test_* database and a loopback site serving it.
 * Requires mysql2, playwright-core and Chromium (or @sparticuz/chromium).
 *
 * YASH_TEST_DB=yash_test_weekly_ui YASH_TEST_ALLOW_WRITES=1 \
 *   YASH_TEST_BASE_URL=http://127.0.0.1:8765 node tests/weekly_manual_ui_test.mjs
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
import { chromium as playwright } from 'playwright-core';

const name = process.env.YASH_TEST_DB || '';
const base = (process.env.YASH_TEST_BASE_URL || '').replace(/\/$/, '');
const url = base ? new URL(base) : null;
if (!/^yash_test_[a-z0-9_]+$/.test(name) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !url || !['http:', 'https:'].includes(url.protocol) || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname)
    || url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback site and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', port: Number(process.env.DB_PORT || 3306),
  user: process.env.DB_USER || 'root', password: process.env.DB_PASS || '', database: name, dateStrings: true });
let browser, oldSiteName, markerInstalled = false, checks = 0;
const marker = 'Manual Weekly Test ' + randomBytes(8).toString('hex');
const equal = (a,b) => JSON.stringify(a) === JSON.stringify(b);
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function value(sql, args = []) { return Object.values(await one(sql, args))[0]; }
function check(ok, message) { if (!ok) throw new Error('FAIL: ' + message); checks++; console.log('PASS: ' + message); }
async function financialState() {
  const tables = { users:'id', commissions:'id', wallet_transactions:'id', payouts:'id', payout_statements:'id',
    payout_statement_rows:'id', weekly_payout_runs:'period_end', weekly_payout_reservations:'payout_id',
    weekly_payout_manual_confirmations:'row_id', weekly_payout_regenerations:'id',
    weekly_payout_regeneration_rows:'row_id', weekly_payout_reservation_archive:'payout_id' };
  return Promise.all(Object.entries(tables).map(([table, order]) => rows(`SELECT * FROM ${table} ORDER BY ${order}`)));
}
async function newContext(options = {}) {
  const ctx = await browser.newContext({ serviceWorkers:'block', ...options });
  await ctx.route('**/*', route => new URL(route.request().url()).origin === url.origin ? route.continue() : route.abort());
  return ctx;
}
async function login(page, path, field, user, password, destination) {
  await page.goto(base + path);
  await page.locator(`[name=${field}]`).fill(user);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/' + destination), page.locator('button[type=submit]').click()]);
}
async function clickAndNavigate(page, label) {
  await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}), page.getByRole('button',{name:label,exact:true}).click()]);
}
async function formData(form) {
  return form.evaluate(f => Object.fromEntries(new FormData(f).entries()));
}
function shift(date, days) { const d = new Date(date); d.setUTCDate(d.getUTCDate() + days); return d; }
const local = new Date(Date.now() + 330 * 60 * 1000);
const today = new Date(Date.UTC(local.getUTCFullYear(), local.getUTCMonth(), local.getUTCDate()));
const saturday = shift(today, -((today.getUTCDay() + 1) % 7 || 7));
const day = d => d.toISOString().slice(0,10);
const sat = day(saturday), old = day(shift(saturday,-21)) + ' 12:00:00';
async function addIncome(id, amount) {
  const [ins] = await db.query("INSERT INTO commissions (user_id,type,amount,bv,note,status,created_at) VALUES (?,'binary',?,0,'Manual UI fixture','credited',?)", [id,amount,old]);
  await db.query('UPDATE users SET wallet_balance=wallet_balance+?,total_earned=total_earned+? WHERE id=?', [amount,amount,id]);
  const balance = await value('SELECT wallet_balance FROM users WHERE id=?',[id]);
  await db.query("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,ref_id,note,created_at) VALUES (?,'credit',?,?,'commission',?,'Manual UI fixture',?)", [id,amount,balance,ins.insertId,old]);
}
async function addMember(username, leg, kyc) {
  const [ins] = await db.query("INSERT INTO users (username,password,full_name,mobile,sponsor_id,placement_id,leg,path,depth,self_bv,is_active,activated_at,status,kyc_status,bank_name,bank_account_no,bank_ifsc,bank_holder,created_at) SELECT ?,password,?,'9876543210',1,1,?,'/',1,3000,1,'2020-01-02 00:00:00','active',?,'Test Bank',?,'TEST0001',?,'2020-01-01 00:00:00' FROM users WHERE id=1", [username,'Manual ' + username,leg,kyc,'123' + username,'Test Holder']);
  const id = ins.insertId;
  await db.query('UPDATE users SET path=? WHERE id=?',['/1/' + id + '/',id]);
  await db.query('INSERT INTO income_matching_state (user_id) VALUES (?)',[id]);
  await db.query("INSERT INTO bv_logs (user_id,kind,bv,balance_after,note,created_at) VALUES (?,'self',3000,3000,'Manual UI evidence','2020-01-02 00:00:00')",[id]);
  return id;
}

try {
  const fresh = await one(`SELECT (SELECT COUNT(*) FROM users) users_n,(SELECT COUNT(*) FROM commissions) commissions_n,
    (SELECT COUNT(*) FROM payouts) payouts_n,(SELECT COUNT(*) FROM payout_statements) statements_n,
    (SELECT COUNT(*) FROM weekly_payout_runs) runs_n,(SELECT COUNT(*) FROM weekly_payout_manual_confirmations) confirmations_n`);
  if (+fresh.users_n !== 1 || Object.entries(fresh).some(([k,v]) => k !== 'users_n' && +v !== 0)) {
    throw new Error('This test requires a freshly seeded disposable database.');
  }
  oldSiteName = await value("SELECT svalue FROM settings WHERE skey='site_name'");
  await db.query("UPDATE settings SET svalue=? WHERE skey='site_name'",[marker]); markerInstalled = true;
  const options = process.env.YASH_TEST_CHROMIUM
    ? {executablePath:process.env.YASH_TEST_CHROMIUM,args:['--no-sandbox']}
    : {executablePath:await (await import('@sparticuz/chromium')).default.executablePath(),
       args:(await import('@sparticuz/chromium')).default.args.filter(a => a !== '--single-process')};
  browser = await playwright.launch({...options,headless:true});
  const guest = await newContext(), superCtx = await newContext(), adminCtx = await newContext(), memberCtx = await newContext();
  const gp = await guest.newPage(), sp = await superCtx.newPage(), ap = await adminCtx.newPage(), mp = await memberCtx.newPage();
  const errors = [];
  for (const p of [gp,sp,ap,mp]) p.on('pageerror', err => errors.push(err.message));
  check((await gp.goto(base + '/superadmin/login.php')).status() === 200 && (await gp.locator('body').innerText()).includes(marker),
    'site marker verifies that the loopback site uses the chosen disposable database');

  await db.query("UPDATE plan_settings SET updated_at='2020-01-01 00:00:00' WHERE id=1");
  await db.query("UPDATE users SET created_at='2020-01-01 00:00:00',self_bv=3000,kyc_status='verified',bank_name='Test Bank',bank_account_no='123456',bank_ifsc='TEST0001',bank_holder='Root Holder' WHERE id=1");
  await db.query("INSERT INTO bv_logs (user_id,kind,bv,balance_after,note,created_at) VALUES (1,'self',3000,3000,'Manual UI evidence','2020-01-02 00:00:00')");
  const below = await addMember('YSH100002','L','verified');
  const kyc = await addMember('YSH100003','R','pending');
  await addIncome(1,1000); await addIncome(below,123.45); await addIncome(kyc,650);
  await login(sp,'/superadmin/login.php','username',process.env.YASH_TEST_ADMIN || 'superadmin',process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123','superadmin/index.php');
  await login(ap,'/admin/login.php','username',process.env.YASH_TEST_CMS_ADMIN || 'admin',process.env.YASH_TEST_CMS_ADMIN_PASSWORD || 'Admin@123','admin/index.php');
  await login(mp,'/login.php','login','YSH100002',process.env.YASH_TEST_MEMBER_PASSWORD || 'User@123','user/index.php');
  let acceptDialog = true, dialogCount = 0;
  sp.on('dialog', async dialog => { dialogCount++; await (acceptDialog ? dialog.accept() : dialog.dismiss()); });
  await sp.goto(base + '/superadmin/payouts.php');
  check(await sp.locator('#weeklyStatements').count() === 1 && await sp.locator('#automaticWeeklyReports').count() === 1
      && await sp.evaluate(() => !!(document.querySelector('#weeklyStatements').compareDocumentPosition(document.querySelector('#automaticWeeklyReports')) & Node.DOCUMENT_POSITION_FOLLOWING)),
    'automatic weekly reports appear below weekly payout statements');
  check(!(await sp.locator('body').innerText()).includes('manual activation alone')
      && await sp.getByRole('button',{name:'📅 Run Due Reports'}).isVisible(),
    'explanatory report copy is hidden while its action remains visible');
  await clickAndNavigate(sp,'📅 Run Due Reports');
  const run = await one('SELECT * FROM weekly_payout_runs WHERE period_end=?',[sat]);
  if (!run || !run.statement_id) throw new Error('Fixture did not generate the current weekly report.');
  const sid = +run.statement_id;
  check(+(await value('SELECT COUNT(*) FROM payout_statement_rows WHERE statement_id=?',[sid])) === 3
      && +(await value('SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=?',[sid])) === 1,
    'the report includes a reserved member and both uncreated below-minimum and KYC-blocked rows');
  await sp.goto(base + '/superadmin/payouts.php?statement=' + sid);
  const form = sp.locator('form.manual-report-payment');
  const button = form.getByRole('button',{name:'Pay All Manually',exact:true});
  check(await button.isVisible() && await button.isEnabled() && (await form.innerText()).includes('3 unpaid member(s)')
      && (await form.innerText()).includes('outside this application')
      && (await form.innerText()).includes('Funding available now'),
    'the manual control checks funding, identifies unpaid rows and requires confirmation of external payment');
  check((await sp.locator('#payoutStatement').innerText()).includes('Holder: Root Holder')
      && (await sp.locator('#payoutStatement').innerText()).includes('Holder: Test Holder'),
    'the payment review displays the saved beneficiary account holders');
  const initial = await formData(form), before = await financialState();
  const noConfirmation = await superCtx.request.post(base + '/superadmin/payouts.php',{form:initial,maxRedirects:0});
  const badCsrf = await superCtx.request.post(base + '/superadmin/payouts.php',{form:{...initial,confirm_manual_paid:'1',_token:'invalid'},maxRedirects:0});
  check(noConfirmation.status() === 302 && [403,419].includes(badCsrf.status()) && equal(await financialState(),before),
    'server requires explicit acknowledgement and a valid CSRF token');
  for (const [ctx,role] of [[guest,'guest'],[adminCtx,'CMS admin'],[memberCtx,'member']]) {
    const response = await ctx.request.post(base + '/superadmin/payouts.php',{form:{...initial,confirm_manual_paid:'1'},maxRedirects:0});
    check(response.status() === 302 && equal(await financialState(),before), role + ' cannot confirm a manual report payment');
  }
  check(!(await form.evaluate(f => f.checkValidity())), 'the browser requires the external-payment checkbox');
  await form.locator('[name=confirm_manual_paid]').check();
  acceptDialog = false;
  for (const method of ['click','enter','requestSubmit']) {
    const prior = dialogCount;
    if (method === 'click') await button.click();
    if (method === 'enter') { await button.focus(); await sp.keyboard.press('Enter'); }
    if (method === 'requestSubmit') await form.evaluate(f => f.requestSubmit());
    check(dialogCount === prior + 1 && equal(await financialState(),before), method + ' prompts once and cancelling leaves all records unchanged');
  }
  acceptDialog = true;
  const savedHolder = await value('SELECT bank_holder FROM payout_statement_rows WHERE statement_id=? AND user_id=1',[sid]);
  await db.query("UPDATE payout_statement_rows SET bank_holder='Changed after review' WHERE statement_id=? AND user_id=1",[sid]);
  const changedSnapshot = await financialState();
  const stale = await superCtx.request.post(base + '/superadmin/payouts.php',{form:{...initial,confirm_manual_paid:'1'},maxRedirects:0});
  check(stale.status() === 302 && equal(await financialState(),changedSnapshot),
    'a stale form cannot confirm a modified beneficiary snapshot');
  await db.query('UPDATE payout_statement_rows SET bank_holder=? WHERE statement_id=? AND user_id=1',[savedHolder,sid]);
  await db.query('UPDATE users SET wallet_balance=wallet_balance-50 WHERE id=?',[below]);
  const shortage = await financialState();
  const shortageNoJs = await newContext({javaScriptEnabled:false}), shortagePage = await shortageNoJs.newPage();
  await login(shortagePage,'/superadmin/login.php','username',process.env.YASH_TEST_ADMIN || 'superadmin',process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123','superadmin/index.php');
  await shortagePage.goto(base + '/superadmin/payouts.php?statement=' + sid);
  check(await shortagePage.getByRole('button',{name:'Pay All Manually',exact:true}).isDisabled()
      && (await shortagePage.locator('body').innerText()).includes('does not have enough available or matching reserved wallet funds')
      && equal(await financialState(),shortage),
    'the no-JavaScript funding check disables the entire batch without writing');
  await shortageNoJs.close();
  await clickAndNavigate(sp,'Pay All Manually');
  check((await sp.locator('body').innerText()).includes('does not have enough available or matching reserved wallet funds')
      && await sp.getByRole('button',{name:'Pay All Manually',exact:true}).isDisabled()
      && equal(await financialState(),shortage),
    'one member shortfall stops the whole batch and disables confirmation until funded');
  await db.query('UPDATE users SET wallet_balance=wallet_balance+50 WHERE id=?',[below]);
  await sp.reload();
  const refreshed = sp.locator('form.manual-report-payment');
  const replay = await formData(refreshed);
  await refreshed.locator('[name=confirm_manual_paid]').check();
  await clickAndNavigate(sp,'Pay All Manually');
  check((await sp.locator('body').innerText()).includes('3 external manual payment(s) recorded as Paid.')
      && (await sp.locator('body').innerText()).includes('No bank transfer was sent')
      && +(await value('SELECT COUNT(*) FROM weekly_payout_manual_confirmations WHERE statement_id=?',[sid])) === 3
      && +(await value("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND type='debit'")) === 3
      && +(await value("SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=? AND status='paid'",[sid])) === 3,
    'confirmed manual payment marks every listed member paid with one debit and audit each; no transfer is sent');
  check(await sp.getByRole('button',{name:'Pay All Manually',exact:true}).count() === 0
      && (await sp.locator('#payoutStatement').innerText()).match(/Paid · Manual/g)?.length === 3,
    'the report shows each manual-paid status and does not offer a duplicate payment');
  const after = await financialState();
  const duplicate = await superCtx.request.post(base + '/superadmin/payouts.php',{form:{...replay,confirm_manual_paid:'1'},maxRedirects:0});
  check(duplicate.status() === 302 && equal(await financialState(),after), 'replayed manual POST cannot create another payment');
  const csv = await (await superCtx.request.get(base + '/superadmin/payouts.php?statement=' + sid + '&download=1')).text();
  check((csv.match(/Paid · Manual/g) || []).length === 3 && !csv.includes('below the payout minimum')
      && csv.includes('Account Holder') && csv.includes('Root Holder') && csv.includes('Test Holder'),
    'CSV exposes saved beneficiary holders and manual-paid statuses without an obsolete unpaid reason');
  await sp.goto(base + '/superadmin/user_view.php?id=' + below);
  check((await sp.locator('body').innerText()).includes('Paid · Manual'), 'superadmin member detail shows the paid manual request');
  for (const path of ['/user/index.php','/user/payout.php','/user/payout-balance.php','/user/receipt.php?statement=' + sid]) {
    await mp.goto(base + path);
    const text = await mp.locator('body').innerText();
    check(text.includes('Paid · Manual') && !text.includes('below the payout minimum'),
      'formerly below-minimum member sees the current paid status on ' + path);
  }
  check(+(await value('SELECT total_withdrawn FROM users WHERE id=?',[below])) === 123.45
      && +(await value('SELECT wallet_balance FROM users WHERE id=?',[below])) === 0,
    'the member wallet and withdrawn total reflect the below-minimum payment once');
  await mp.goto(base + '/user/wallet.php');
  check((await mp.locator('body').innerText()).includes('Weekly payout report marked paid.')
      && !(await mp.locator('body').innerText()).includes('marked paid manually'),
    'the member wallet uses an identity-free summary for the manual payout debit');

  // Regenerate one statement with new, below-minimum income to exercise the
  // confirmation on a browser with JavaScript completely disabled.
  await addIncome(below,101);
  const noJsCtx = await newContext({javaScriptEnabled:false});
  const np = await noJsCtx.newPage();
  await login(np,'/superadmin/login.php','username',process.env.YASH_TEST_ADMIN || 'superadmin',process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123','superadmin/index.php');
  await np.goto(base + '/superadmin/payouts.php?statement=' + sid);
  await np.locator('[name=confirm_regenerate]').check();
  await clickAndNavigate(np,'Regenerate Statement');
  const noJsForm = np.locator('form.manual-report-payment');
  check(await noJsForm.isVisible() && (await noJsForm.innerText()).includes('1 unpaid member(s)')
      && !(await noJsForm.evaluate(f => f.checkValidity())),
    'no-JavaScript page retains the acknowledgement and manual button after regeneration');
  const noJsData = await formData(noJsForm), noJsBefore = await financialState();
  const noJsMissing = await noJsCtx.request.post(base + '/superadmin/payouts.php',{form:noJsData,maxRedirects:0});
  check(noJsMissing.status() === 302 && equal(await financialState(),noJsBefore), 'no-JavaScript requests still require server-side confirmation');
  await noJsForm.locator('[name=confirm_manual_paid]').check();
  await clickAndNavigate(np,'Pay All Manually');
  check((await np.locator('body').innerText()).includes('1 external manual payment(s) recorded as Paid.')
      && +(await value('SELECT COUNT(*) FROM weekly_payout_manual_confirmations WHERE statement_id=?',[sid])) === 4
      && +(await value('SELECT total_withdrawn FROM users WHERE id=?',[below])) === 224.45,
    'acknowledged no-JavaScript payment records only the new below-minimum amount');
  await mp.goto(base + '/user/receipt.php?statement=' + sid);
  const receipt = await mp.locator('#receipt').innerText();
  check(receipt.includes('Paid · Manual') && receipt.includes('Earlier payouts on this same statement')
      && (receipt.match(/Paid · Manual/g) || []).length >= 2,
    'member receipt retains earlier manual payment after same-statement regeneration');

  // Reproduce an older statement: one request was debited at creation and
  // one below-minimum row never had a request or a reservation.
  const legacyHeld = await addMember('YSH100004','L','verified');
  const legacyUncreated = await addMember('YSH100005','R','verified');
  await addIncome(legacyHeld,650); await addIncome(legacyUncreated,115);
  const [legacyRequest] = await db.query(`INSERT INTO payouts
    (user_id,request_no,amount,tds_amount,admin_charge,net_amount,status,bank_name,bank_account_no,bank_ifsc,bank_holder,created_at)
    SELECT id,'LEGACY-UI-HELD',650,32.50,32.50,585,'pending',bank_name,bank_account_no,bank_ifsc,bank_holder,NOW()
    FROM users WHERE id=?`,[legacyHeld]);
  await db.query('UPDATE users SET wallet_balance=wallet_balance-650 WHERE id=?',[legacyHeld]);
  await db.query("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,ref_id,note,created_at) VALUES (?,'debit',650,0,'payout',?,'Legacy held fixture',NOW())",[legacyHeld,legacyRequest.insertId]);
  const legacyDate = day(shift(saturday,-5)); // Keep the historical, non-Saturday cutoff intact.
  const [legacyHeader] = await db.query(`INSERT INTO payout_statements
    (run_ts,period_date,total_gross,total_tds,total_admin,total_net,members_done,members_blocked,created_at)
    VALUES (NOW(),?,650,32.50,32.50,585,1,1,NOW())`,[legacyDate]);
  const legacyId = legacyHeader.insertId;
  await db.query(`INSERT INTO payout_statement_rows
    (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,bank_ok,gross,tds,admin_charge,net,payout_done,payout_id)
    SELECT ?,u.id,u.username,u.full_name,u.mobile,u.bank_name,u.bank_account_no,u.bank_ifsc,u.bank_holder,u.kyc_status,1,
      p.amount,p.tds_amount,p.admin_charge,p.net_amount,1,p.id FROM users u JOIN payouts p ON p.user_id=u.id WHERE p.id=?`,[legacyId,legacyRequest.insertId]);
  await db.query(`INSERT INTO payout_statement_rows
    (statement_id,user_id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,bank_ok,gross,tds,admin_charge,net,payout_done,reason)
    SELECT ?,id,username,full_name,mobile,bank_name,bank_account_no,bank_ifsc,bank_holder,kyc_status,1,115,5.75,5.75,103.50,0,'Below minimum'
    FROM users WHERE id=?`,[legacyId,legacyUncreated]);
  await sp.goto(base + '/superadmin/payouts.php?statement=' + legacyId);
  const legacyForm = sp.locator('form.manual-report-payment');
  check(await legacyForm.isVisible() && (await legacyForm.innerText()).includes('2 unpaid member(s)')
      && (await sp.locator('body').innerText()).includes('Legacy report')
      && (await sp.locator('body').innerText()).includes('Regeneration unavailable'),
    'legacy report offers manual payment while retaining its original non-Saturday cutoff');
  const legacyReplay = await formData(legacyForm);
  await legacyForm.locator('[name=confirm_manual_paid]').check();
  await clickAndNavigate(sp,'Pay All Manually');
  check((await sp.locator('body').innerText()).includes('2 external manual payment(s) recorded as Paid.')
      && (await sp.locator('#payoutStatement').innerText()).match(/Paid · Manual/g)?.length === 2
      && +(await value('SELECT COUNT(*) FROM weekly_payout_manual_confirmations WHERE statement_id=?',[legacyId])) === 2,
    'legacy report records both the held and below-minimum rows as paid');
  check(+(await value("SELECT COUNT(*) FROM wallet_transactions WHERE ref_type='payout' AND ref_id=?",[legacyRequest.insertId])) === 1
      && +(await value('SELECT wallet_balance FROM users WHERE id=?',[legacyHeld])) === 0
      && +(await value('SELECT total_withdrawn FROM users WHERE id=?',[legacyHeld])) === 650
      && +(await value('SELECT COUNT(*) FROM weekly_payout_reservations WHERE statement_id=?',[legacyId])) === 0,
    'legacy held request is not debited twice or converted to a reservation');
  const legacyAfter = await financialState();
  await superCtx.request.post(base + '/superadmin/payouts.php',{form:{...legacyReplay,confirm_manual_paid:'1'},maxRedirects:0});
  check(equal(await financialState(),legacyAfter), 'replaying a legacy manual payment leaves all financial records unchanged');
  const legacyCsv = await (await superCtx.request.get(base + '/superadmin/payouts.php?statement=' + legacyId + '&download=1')).text();
  check((legacyCsv.match(/Paid · Manual/g) || []).length === 2, 'legacy CSV reflects both manual-paid statuses');
  const legacyCtx = await newContext(), lp = await legacyCtx.newPage();
  await login(lp,'/login.php','login','YSH100005',process.env.YASH_TEST_MEMBER_PASSWORD || 'User@123','user/index.php');
  for (const path of ['/user/index.php','/user/payout.php','/user/payout-balance.php','/user/receipt.php?statement=' + legacyId]) {
    await lp.goto(base + path);
    check((await lp.locator('body').innerText()).includes('Paid · Manual'), 'legacy below-minimum member sees paid status on ' + path);
  }

  await mp.goto(base + '/user/add-member.php');
  check((await mp.locator('body').innerText()).includes('Network position')
      && await mp.getByText('Selected',{exact:true}).isVisible() && await mp.locator('select[name=leg]').isVisible()
      && !(await mp.locator('body').innerText()).includes('New members are placed inside your own network'),
    'member registration hides description but retains the position status and leg control');
  await mp.goto(base + '/user/kyc.php');
  check(await mp.getByText('JPG, PNG, GIF or WEBP',{exact:false}).first().isVisible()
      && await mp.locator('input[name=pan_card]').count() === 1
      && !(await mp.locator('body').innerText()).includes('Uploading new documents sends your KYC for verification again'),
    'member KYC hides explanatory text but retains upload controls and file restrictions');
  await mp.goto(base + '/user/password.php');
  const passwordToken = await mp.locator('input[name=_token]').first().inputValue();
  check((await mp.locator('body').innerText()).includes('Minimum 8 characters with letters and numbers'),
    'password requirements remain visible');
  await memberCtx.request.post(base + '/user/password.php',{form:{_token:passwordToken,current:'wrong',new:'x',new2:'y'},maxRedirects:0});
  await mp.goto(base + '/user/password.php');
  check((await mp.locator('body').innerText()).includes('Current password is incorrect'),
    'server-side password validation remains visible');
  await mp.goto(base + '/user/plan.php');
  check((await mp.locator('body').innerText()).includes('First-match bonus earned')
      && !(await mp.locator('body').innerText()).includes('When an immediate placement child you directly sponsor'),
    'member plan retains monetary labels while hiding descriptive paragraphs');
  await mp.goto(base + '/user/shop.php');
  check(await mp.getByRole('button',{name:'+ Add',exact:true}).count() > 0
      && !(await mp.locator('body').innerText()).includes('As a distributor you buy at'),
    'shop controls remain usable while explanatory copy is hidden');
  await Promise.all([mp.waitForNavigation({waitUntil:'domcontentloaded'}),mp.getByRole('button',{name:'+ Add',exact:true}).first().click()]);
  await mp.goto(base + '/user/cart.php');
  const cartText = await mp.locator('body').innerText();
  check(await mp.locator('input[name=payment_mode]').count() === 3 && await mp.locator('input[name=txn_ref]').isVisible()
      && cartText.includes('authorization required') && cartText.includes('reference required')
      && !cartText.includes('pay cash to the company / your distributor'),
    'cart keeps payment options, amounts and validation while hiding long descriptions');
  await mp.goto(base + '/user/payout-balance.php');
  check((await mp.locator('body').innerText()).includes('Minimum request:')
      && (await mp.locator('body').innerText()).includes('Paid · Manual'),
    'payout validation and current payment status remain visible');
  await sp.goto(base + '/superadmin/add-member.php');
  await sp.locator('#sponsor').fill('YSH100001');
  await sp.waitForFunction(() => document.querySelector('#sponsor_name').textContent.includes('✓'));
  check(await sp.locator('#sponsor_name').isVisible() && (await sp.locator('#sponsor_name').innerText()).includes('YSH100001'),
    'superadmin live sponsor validation remains visible');
  await sp.locator('#sponsor').fill('NOT-FOUND-TEST');
  await sp.waitForFunction(() => document.querySelector('#sponsor_name').textContent.includes('Sponsor not found'));
  check(await sp.locator('#sponsor_name').isVisible(), 'sponsor validation errors remain visible');
  await sp.goto(base + '/superadmin/plan.php');
  check(await sp.locator('input[name=activation_bv]').isVisible() && (await sp.locator('body').innerText()).includes('Last updated:')
      && !(await sp.locator('body').innerText()).includes("A member's Self BV establishes joining eligibility"),
    'superadmin plan retains inputs and update status, without explanatory hints');
  await np.goto(base + '/superadmin/bulk_members.php');
  check((await np.locator('.panel-status').filter({hasText:'Initial password: User ID'}).count()) === 2
      && await np.getByRole('button',{name:'🗑️ Wipe Unused Network (keep root)'}).isVisible()
      && !(await np.locator('body').innerText()).includes('creates many members at once with shared contact details'),
    'bulk actions retain password values, safety status and controls without JavaScript or explanatory copy');
  const document = await one('SELECT id,file FROM documents ORDER BY id LIMIT 1');
  await db.query("UPDATE documents SET file='downloads/test-document.pdf' WHERE id=?",[document.id]);
  await sp.goto(base + '/superadmin/documents.php?edit=' + document.id);
  check(await sp.getByRole('link',{name:'downloads/test-document.pdf'}).isVisible(),
    'editing a document retains the current-file link');
  await db.query('UPDATE documents SET file=? WHERE id=?',[document.file,document.id]);
  await ap.goto(base + '/admin/product_edit.php');
  check((await ap.locator('body').innerText()).includes('Price at which distributors buy from their dashboard shop.'),
    'CMS admin explanatory text remains unchanged');
  check(errors.length === 0, 'tested pages produce no JavaScript errors');
  console.log(`OK: manual weekly payout UI/security (${checks} checks)`);
} finally {
  if (browser) await browser.close();
  if (markerInstalled) await db.query("UPDATE settings SET svalue=? WHERE skey='site_name'",[oldSiteName]);
  await db.end();
}
