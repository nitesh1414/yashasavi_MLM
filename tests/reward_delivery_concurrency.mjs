/*
 * Concurrency check for reward delivery. Use two separate local PHP test
 * servers pointed at the SAME disposable seeded yash_test_* database. Never
 * run against production: superadmin visits can generate weekly payouts.
 * Requires Node.js 20+ and mysql2; see README for the safety flags.
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
const dbName = process.env.YASH_TEST_DB || '';
const bases = [process.env.YASH_TEST_BASE_URL || '', process.env.YASH_TEST_SECOND_BASE_URL || ''];
const validBase = text => { try { return ['127.0.0.1','localhost','[::1]'].includes(new URL(text).hostname); } catch { return false; } };
if (!/^yash_test_[a-z0-9_]+$/.test(dbName) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !bases.every(validBase) || bases[0] === bases[1]) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, two different loopback URLs and YASH_TEST_ALLOW_WRITES=1.');
}
const connect = () => mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1', user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '', database: dbName });
const db = await connect(); const lock = await connect();
let checks = 0, locked = false, restorePoints = null;
const rewardIds = [], prefix = 'Race ' + randomBytes(5).toString('hex');
function check(ok, message) { if (!ok) throw new Error('FAIL: ' + message); checks++; console.log('PASS: ' + message); }
async function rows(sql, args = []) { return (await db.query(sql, args))[0]; }
async function one(sql, args = []) { return (await rows(sql, args))[0]; }
async function snapshot() {
  return JSON.stringify([await rows('SELECT id,reward_points,wallet_balance,total_earned,total_withdrawn FROM users ORDER BY id'),
    await rows('SELECT * FROM commissions ORDER BY id'), await rows('SELECT * FROM wallet_transactions ORDER BY id'),
    await rows('SELECT * FROM payouts ORDER BY id'), await rows('SELECT * FROM payout_statements ORDER BY id'),
    await rows('SELECT * FROM payout_statement_rows ORDER BY id'), await rows('SELECT * FROM weekly_payout_runs ORDER BY period_end'),
    await rows('SELECT * FROM weekly_payout_reservations ORDER BY payout_id')]);
}
function client(base) {
  let cookie = '';
  return async (path, form) => {
    const headers = {}; if (cookie) headers.cookie = cookie;
    if (form) headers['content-type'] = 'application/x-www-form-urlencoded';
    const res = await fetch(base + path, { method: form ? 'POST' : 'GET', headers,
      body: form ? new URLSearchParams(form) : undefined, redirect: 'manual' });
    for (const value of res.headers.getSetCookie()) cookie = value.split(';')[0];
    return { status: res.status, location: res.headers.get('location') || '', text: await res.text() };
  };
}
const token = html => html.match(/name="_token" value="([^"]+)"/)?.[1];
async function createReward(points, title) {
  const [r] = await db.query("INSERT INTO award_rewards (points,reward_title,reward_type,amount,status,sort_order,created_at) VALUES (?,?,'item',0,'active',0,NOW())", [points,title]);
  rewardIds.push(r.insertId); return r.insertId;
}
async function together(lockSql, params, first, second) {
  await lock.beginTransaction(); locked = true;
  await lock.query(lockSql, params);
  // Both independent HTTP processes queue behind the same InnoDB row lock.
  const pending = [first(), second()];
  await new Promise(resolve => setTimeout(resolve, 600));
  await lock.commit(); locked = false;
  return Promise.all(pending);
}
try {
  const memberName = process.env.YASH_TEST_MEMBER || 'YSH100002';
  const member = await one('SELECT id,reward_points FROM users WHERE username=?', [memberName]);
  if (!member || Number(member.reward_points) < 1) throw new Error('A positive-point demo member is required.');
  const reward = await createReward(member.reward_points, prefix + ' duplicate');
  const raceReward = await createReward(member.reward_points, prefix + ' identity');
  const eligibilityReward = await createReward(member.reward_points, prefix + ' eligibility');
  const adminClients = [];
  for (const base of bases) {
    const m = client(base); let page = await m('/login.php');
    await m('/login.php', { _token: token(page.text), login: memberName, password: process.env.YASH_TEST_MEMBER_PASSWORD || memberName });
    page = await m('/user/index.php');
    check(page.status === 200 && page.text.includes(prefix + ' duplicate'), 'server ' + base + ' uses the selected disposable database');
    const a = client(base); page = await a('/superadmin/login.php');
    await a('/superadmin/login.php', { _token: token(page.text), username: process.env.YASH_TEST_ADMIN || 'superadmin', password: process.env.YASH_TEST_ADMIN_PASSWORD || 'Super@123' });
    page = await a('/superadmin/reward_deliveries.php?reward=' + reward);
    check(page.status === 200 && page.text.includes(`data-delivery-user="${member.id}"`) && !!token(page.text), 'independent superadmin session is ready');
    adminClients.push({ request: a, csrf: token(page.text) });
  }
  const before = await snapshot(); // auto-generated weekly reports, if due, are already accounted for
  const form = (csrf, id, status) => ({ _token: csrf, action: 'set_delivery', user_id: String(member.id), reward_id: String(id), delivery_status: status });
  let result = await together('SELECT id FROM users WHERE id=? FOR UPDATE', [member.id],
    () => adminClients[0].request('/superadmin/reward_deliveries.php', form(adminClients[0].csrf, reward, 'delivered')),
    () => adminClients[1].request('/superadmin/reward_deliveries.php', form(adminClients[1].csrf, reward, 'delivered')));
  check(result.every(r => r.status === 302) && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,reward])).status === 'delivered'
    && Number((await one('SELECT COUNT(*) n FROM reward_delivery_events WHERE user_id=? AND reward_id=?', [member.id,reward])).n) === 1,
    'simultaneous delivered submissions commit one status and one history event');
  result = await together('SELECT id FROM users WHERE id=? FOR UPDATE', [member.id],
    () => adminClients[0].request('/superadmin/reward_deliveries.php', form(adminClients[0].csrf, reward, 'in_process')),
    () => adminClients[1].request('/superadmin/reward_deliveries.php', form(adminClients[1].csrf, reward, 'in_process')));
  check(result.every(r => r.status === 302) && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,reward])).status === 'in_process'
    && Number((await one('SELECT COUNT(*) n FROM reward_delivery_events WHERE user_id=? AND reward_id=?', [member.id,reward])).n) === 2,
    'simultaneous in-process corrections commit only one additional history event');
  result = await together('SELECT id FROM users WHERE id=? FOR UPDATE', [member.id],
    () => adminClients[0].request('/superadmin/reward_deliveries.php', form(adminClients[0].csrf, reward, 'not_delivered')),
    () => adminClients[1].request('/superadmin/reward_deliveries.php', form(adminClients[1].csrf, reward, 'not_delivered')));
  check(result.every(r => r.status === 302) && (await one('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,reward])).status === 'not_delivered'
    && Number((await one('SELECT COUNT(*) n FROM reward_delivery_events WHERE user_id=? AND reward_id=?', [member.id,reward])).n) === 3,
    'simultaneous not-delivered corrections commit only one additional history event');
  result = await together('SELECT id FROM users WHERE id=? FOR UPDATE', [member.id],
    () => adminClients[0].request('/superadmin/reward_deliveries.php', form(adminClients[0].csrf, reward, 'in_process')),
    () => adminClients[1].request('/superadmin/reward_deliveries.php', form(adminClients[1].csrf, reward, 'delivered')));
  const changes = await rows('SELECT id,status FROM reward_delivery_events WHERE user_id=? AND reward_id=? ORDER BY id', [member.id,reward]);
  const current = await one('SELECT s.status,e.status event_status,s.last_event_id FROM reward_delivery_status s JOIN reward_delivery_events e ON e.id=s.last_event_id WHERE s.user_id=? AND s.reward_id=?', [member.id,reward]);
  check(result.every(r => r.status === 302) && changes.length === 5
    && ['delivered','in_process'].every(status => changes.slice(-2).some(event => event.status === status))
    && current.status === current.event_status && Number(current.last_event_id) === Number(changes.at(-1).id),
    'concurrent different statuses serialize and the current status matches the latest audit event');

  await lock.beginTransaction(); locked = true;
  await lock.query('SELECT id FROM users WHERE id=? FOR UPDATE', [member.id]);
  const pendingEligibility = adminClients[0].request('/superadmin/reward_deliveries.php', form(adminClients[0].csrf, eligibilityReward, 'in_process'));
  await new Promise(resolve => setTimeout(resolve, 600));
  await lock.query('UPDATE users SET reward_points=0 WHERE id=?', [member.id]);
  await lock.commit(); locked = false; restorePoints = { id: member.id, points: member.reward_points };
  const eligibilityResult = await pendingEligibility;
  check(eligibilityResult.status === 302 && !(await one('SELECT user_id FROM reward_delivery_status WHERE user_id=? AND reward_id=?', [member.id,eligibilityReward]))
    && Number((await one('SELECT COUNT(*) n FROM reward_delivery_events WHERE user_id=? AND reward_id=?', [member.id,eligibilityReward])).n) === 0,
    'eligibility is rechecked under the member lock before starting processing');
  await db.query('UPDATE users SET reward_points=? WHERE id=?', [restorePoints.points,restorePoints.id]); restorePoints = null;
  const editForm = { _token: adminClients[1].csrf, action: 'save', points: String(member.reward_points), reward_title: prefix + ' changed',
    reward_type: 'item', amount: '0', description: '', status: 'active', sort_order: '0' };
  result = await together('SELECT id FROM award_rewards WHERE id=? FOR UPDATE', [raceReward],
    () => adminClients[0].request('/superadmin/reward_deliveries.php', form(adminClients[0].csrf, raceReward, 'delivered')),
    () => adminClients[1].request('/superadmin/rewards.php?edit=' + raceReward, editForm));
  const recorded = await one('SELECT reward_title FROM reward_delivery_events WHERE user_id=? AND reward_id=?', [member.id,raceReward]);
  const configured = await one('SELECT reward_title FROM award_rewards WHERE id=?', [raceReward]);
  check(result[0].status === 302 && [200,302].includes(result[1].status) && !!recorded
    && recorded.reward_title === configured.reward_title, 'concurrent editing cannot relabel an already-recorded delivery');
  check(await snapshot() === before, 'concurrent delivery updates leave financial records unchanged');
  console.log('OK: reward delivery concurrency (' + checks + ' checks)');
} finally {
  if (locked) await lock.rollback().catch(() => {});
  if (restorePoints) await db.query('UPDATE users SET reward_points=? WHERE id=?', [restorePoints.points,restorePoints.id]).catch(() => {});
  for (const id of rewardIds) {
    await db.query('DELETE FROM reward_delivery_status WHERE reward_id=?', [id]).catch(() => {});
    await db.query('DELETE FROM reward_delivery_events WHERE reward_id=?', [id]).catch(() => {});
    await db.query('DELETE FROM award_rewards WHERE id=?', [id]).catch(() => {});
  }
  await lock.end(); await db.end();
}
