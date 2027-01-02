/*
 * DESTRUCTIVE upgrade HTTP test: temporarily narrows reward-delivery enums and
 * runs the generic installer upgrader. Use ONLY a disposable seeded yash_test_*
 * database and its dedicated loopback site. It may write reference content.
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
const name = process.env.YASH_TEST_DB || '';
const base = process.env.YASH_TEST_BASE_URL || '';
let parsed; try { parsed = new URL(base); } catch {}
if (!/^yash_test_[a-z0-9_]+$/.test(name) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !parsed || !['127.0.0.1','localhost','[::1]'].includes(parsed.hostname)) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback site and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '', database: name });
let checks = 0, rewardId, alteredEvents = false, alteredStatus = false;
const check = (ok, msg) => { if (!ok) throw new Error('FAIL: ' + msg); checks++; console.log('PASS: ' + msg); };
const rows = async (sql, params = []) => (await db.query(sql, params))[0];
const one = async (sql, params = []) => (await rows(sql, params))[0];
const token = html => html.match(/name="_token" value="([^"]+)"/)?.[1];
function client() {
  let cookie = '';
  return async (path, form) => {
    const headers = {}; if (cookie) headers.cookie = cookie;
    if (form) headers['content-type'] = 'application/x-www-form-urlencoded';
    const r = await fetch(base + path, { method: form ? 'POST' : 'GET', headers,
      body: form ? new URLSearchParams(form) : undefined, redirect: 'manual' });
    for (const c of r.headers.getSetCookie()) cookie = c.split(';')[0];
    return { status: r.status, location: r.headers.get('location') || '', text: await r.text() };
  };
}
async function financialSnapshot() {
  return JSON.stringify([await rows('SELECT id,self_bv,left_bv,right_bv,matched_pairs,reward_points,rank_id,wallet_balance,total_earned,total_withdrawn FROM users ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'), await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'), await rows('SELECT * FROM payout_statements ORDER BY id'),
    await rows('SELECT * FROM payout_statement_rows ORDER BY id'), await rows('SELECT * FROM weekly_payout_runs ORDER BY period_end'),
    await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id'), await rows('SELECT * FROM points_logs ORDER BY id'),
    await rows('SELECT * FROM plan_settings ORDER BY id'),
    await rows("SELECT skey,svalue FROM settings WHERE skey IN ('dashboard_tour_points','dashboard_tour_amount') ORDER BY skey")]);
}
async function deliverySnapshot() {
  return JSON.stringify([await rows('SELECT * FROM reward_delivery_status ORDER BY user_id,reward_id'),
    await rows('SELECT * FROM reward_delivery_events ORDER BY id')]);
}
async function columnTypes() {
  return (await rows("SELECT TABLE_NAME,COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('reward_delivery_events','reward_delivery_status') AND COLUMN_NAME='status' ORDER BY TABLE_NAME")).map(r => r.COLUMN_TYPE.toLowerCase());
}
try {
  const newType = "enum('not_delivered','delivered','in_process')";
  const oldType = "enum('not_delivered','delivered')";
  const types = await columnTypes();
  if (types.length !== 2 || types.some(type => type !== newType)
      || Number((await one("SELECT COUNT(*) n FROM reward_delivery_events WHERE status='in_process' OR status='' ")).n)
      || Number((await one("SELECT COUNT(*) n FROM reward_delivery_status WHERE status='in_process' OR status='' ")).n)) {
    throw new Error('Refusing to narrow anything other than a clean three-state disposable schema with no in-process or invalid rows.');
  }
  const memberName = process.env.YASH_TEST_MEMBER || 'YSH100002';
  const member = await one('SELECT id,username,full_name,reward_points FROM users WHERE username=?', [memberName]);
  const admin = await one("SELECT id,username,name FROM admins WHERE role='superadmin' AND status='active' ORDER BY id LIMIT 1");
  if (!member || Number(member.reward_points) < 1 || !admin) throw new Error('Seeded positive-point member and superadmin required.');
  await db.query("ALTER TABLE reward_delivery_events MODIFY status ENUM('not_delivered','delivered') NOT NULL"); alteredEvents = true;
  await db.query("ALTER TABLE reward_delivery_status MODIFY status ENUM('not_delivered','delivered') NOT NULL"); alteredStatus = true;
  const title = 'Legacy upgrade fixture ' + randomBytes(5).toString('hex');
  const [reward] = await db.query("INSERT INTO award_rewards (points,reward_title,reward_type,amount,status,sort_order,created_at) VALUES (?,?,'item',0,'active',0,NOW())", [member.reward_points, title]);
  rewardId = reward.insertId;
  const [event] = await db.query('INSERT INTO reward_delivery_events (user_id,reward_id,status,member_username,member_name,reward_title,required_points,member_points,admin_id,admin_username,admin_name,created_at) VALUES (?,?,\'delivered\',?,?,?,?,?,?,?,?,NOW())',
    [member.id,rewardId,member.username,member.full_name,title,member.reward_points,member.reward_points,admin.id,admin.username,admin.name]);
  await db.query("INSERT INTO reward_delivery_status (user_id,reward_id,status,updated_by,updated_at,last_event_id) VALUES (?,?,'delivered',?,NOW(),?)", [member.id,rewardId,admin.id,event.insertId]);
  const anon = client(), memberClient = client(), adminClient = client(), superClient = client();
  let p = await anon('/install/upgrade.php');
  check(p.status === 302 && p.location.includes('login.php'), 'anonymous users cannot run the upgrader');
  p = await memberClient('/login.php');
  await memberClient('/login.php', { _token: token(p.text), login: memberName, password: process.env.YASH_TEST_MEMBER_PASSWORD || memberName });
  p = await memberClient('/install/upgrade.php', { _token: 'forged' });
  check(p.status === 302 && p.location.includes('login.php'), 'members cannot run the upgrader');
  p = await adminClient('/admin/login.php');
  await adminClient('/admin/login.php', { _token: token(p.text), username: process.env.YASH_TEST_CMS_ADMIN || 'admin', password: process.env.YASH_TEST_CMS_ADMIN_PASSWORD || 'Admin@123' });
  p = await adminClient('/install/upgrade.php', { _token: 'forged' });
  check(p.status === 302 && p.location.includes('login.php'), 'CMS admins cannot run the upgrader');
  p = await superClient('/superadmin/login.php');
  await superClient('/superadmin/login.php', { _token: token(p.text), username: process.env.YASH_TEST_ADMIN || 'superadmin', password: process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123' });
  const beforeFinancial = await financialSnapshot(), beforeDelivery = await deliverySnapshot();
  p = await memberClient('/user/index.php');
  check(p.status === 200 && p.text.includes(`data-reward="${rewardId}"`) && p.text.includes('Status unavailable'),
    'an unmigrated installation does not falsely describe its existing delivery');
  p = await superClient('/install/upgrade.php');
  check(p.status === 200 && p.text.includes('older database schema') && !!token(p.text), 'the upgrader detects the two old enums');
  const csrf = token(p.text);
  p = await superClient('/install/upgrade.php', { _token: 'invalid' });
  check([403,419].includes(p.status) && (await columnTypes()).every(type => type === oldType)
    && await deliverySnapshot() === beforeDelivery, 'an invalid CSRF token cannot start the upgrade');
  p = await superClient('/install/upgrade.php', { _token: csrf });
  check(p.status === 200 && p.text.includes('Upgrade complete') && p.text.includes('Reward delivery status and history support In process')
    && (await columnTypes()).every(type => type === newType), 'the real upgrader widens both existing enums');
  alteredEvents = false; alteredStatus = false;
  check(await deliverySnapshot() === beforeDelivery && await financialSnapshot() === beforeFinancial,
    'the real upgrade preserves legacy deliveries, points, accounting and Car/Tour settings');
  p = await superClient('/install/upgrade.php');
  check(p.status === 200 && p.text.includes('Database is already up to date'), 'the upgrade overview recognizes the new schema');
  p = await superClient('/superadmin/reward_deliveries.php', { _token: csrf, action: 'set_delivery',
    user_id: String(member.id), reward_id: String(rewardId), delivery_status: 'in_process' });
  check(p.status === 302 && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,rewardId])).status === 'in_process',
    'the upgraded installation can record the new state');
  const afterChange = await deliverySnapshot();
  p = await superClient('/install/upgrade.php', { _token: csrf });
  check(p.status === 200 && p.text.includes('Upgrade complete') && await deliverySnapshot() === afterChange
    && await financialSnapshot() === beforeFinancial, 'rerunning the upgrader preserves in-process history and financial data');
  console.log('OK: reward delivery upgrader HTTP (' + checks + ' checks)');
} finally {
  if (alteredEvents) await db.query("ALTER TABLE reward_delivery_events MODIFY status ENUM('not_delivered','delivered','in_process') NOT NULL").catch(() => {});
  if (alteredStatus) await db.query("ALTER TABLE reward_delivery_status MODIFY status ENUM('not_delivered','delivered','in_process') NOT NULL").catch(() => {});
  if (rewardId) {
    await db.query('DELETE FROM reward_delivery_status WHERE reward_id=?', [rewardId]).catch(() => {});
    await db.query('DELETE FROM reward_delivery_events WHERE reward_id=?', [rewardId]).catch(() => {});
    await db.query('DELETE FROM award_rewards WHERE id=?', [rewardId]).catch(() => {});
  }
  await db.end();
}
