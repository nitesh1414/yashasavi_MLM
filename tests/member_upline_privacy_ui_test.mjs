/*
 * Member-upline visibility and registration integration test.
 * DESTRUCTIVE: run only against a separately seeded, disposable yash_test_*
 * database and a loopback test site configured for the same database.
 * Requires mysql2, playwright-core and Chromium (or @sparticuz/chromium).
 * A superadmin page visit may independently generate due weekly reports.
 */
import { randomBytes } from 'node:crypto';
import mysql from 'mysql2/promise';
import { chromium as playwright } from 'playwright-core';

const dbName = process.env.YASH_TEST_DB || '';
const base = (process.env.YASH_TEST_BASE_URL || '').replace(/\/$/, '');
const parsed = base ? new URL(base) : null;
if (!/^yash_test_[a-z0-9_]+$/.test(dbName) || process.env.YASH_TEST_ALLOW_WRITES !== '1'
    || !parsed || !['http:', 'https:'].includes(parsed.protocol)
    || !['127.0.0.1', 'localhost', '[::1]'].includes(parsed.hostname)
    || parsed.username || parsed.password || parsed.pathname !== '/' || parsed.search || parsed.hash) {
  throw new Error('Refusing to run without a disposable yash_test_* DB, loopback site root and YASH_TEST_ALLOW_WRITES=1.');
}
const db = await mysql.createConnection({ host: process.env.DB_HOST || '127.0.0.1',
  port: Number(process.env.DB_PORT || 3306), user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '', database: dbName });
const suffix = randomBytes(4).toString('hex').toUpperCase();
const prefix = 'UP' + suffix;
let browser, checks = 0;
function check(ok, message) {
  if (!ok) throw new Error('FAIL: ' + message);
  checks++; console.log('PASS: ' + message);
}
async function rows(sql, params = []) { return (await db.query(sql, params))[0]; }
async function one(sql, params = []) { return (await rows(sql, params))[0]; }
async function login(page, path, field, name, password, destination) {
  await page.goto(base + path, { waitUntil: 'domcontentloaded' });
  await page.locator(`[name=${field}]`).fill(name);
  await page.locator('[name=password]').fill(password);
  await Promise.all([page.waitForURL('**/' + destination), page.locator('button[type=submit]').click()]);
}
async function insertUser(code, name, sponsorId, parent, leg, password, mobile) {
  const username = prefix + code;
  const email = username.toLowerCase() + '@example.test';
  const [result] = await db.query("INSERT INTO users (username,password,full_name,email,mobile,sponsor_id,placement_id,leg,path,depth,status,created_at) VALUES (?,?,?,?,?,?,?,?,'/',?,'active',NOW())",
    [username, password, name, email, mobile, sponsorId, parent.id, leg, Number(parent.depth) + 1]);
  const user = { id: result.insertId, username, full_name: name, email, mobile,
    path: parent.path + result.insertId + '/', depth: Number(parent.depth) + 1 };
  await db.query('UPDATE users SET path=? WHERE id=?', [user.path, user.id]);
  return user;
}
function hiddenFrom(html, people) {
  return people.every(person => [person.username, person.full_name, person.email, person.mobile]
    .filter(Boolean).every(value => !html.toLowerCase().includes(value.toLowerCase())));
}
function noSponsorFields(html) {
  return !/data-current-sponsor-(?:id|name)|<(?:dt|td)\b[^>]*>\s*(?:sponsor(?:\s+(?:id|name))?|placement parent)\s*</i.test(html);
}
async function body(page, path) {
  const response = await page.goto(base + path, { waitUntil: 'domcontentloaded' });
  if (!response || response.status() !== 200) throw new Error(`Unexpected response for ${path}: ${response?.status()}`);
  // Inspect the original network response, not a DOM modified by JavaScript.
  return response.text();
}
async function formToken(page) { return page.locator('input[name=_token]').first().inputValue(); }
async function postRegistration(context, path, token, name, extra = {}) {
  return context.request.post(base + path, { form: { _token: token, full_name: name,
    mobile: '9876543210', city: 'Nagpur', state: 'Maharashtra', leg: 'R', ...extra }, maxRedirects: 0 });
}
async function registrationShare(page) {
  // Capture both the text drawn into the image and the actual text-share
  // fallback, without opening an external app or saving a download.
  await page.evaluate(() => {
    window.__cardText = [];
    const fillText = CanvasRenderingContext2D.prototype.fillText;
    CanvasRenderingContext2D.prototype.fillText = function (...args) {
      window.__cardText.push(String(args[0]));
      return fillText.apply(this, args);
    };
    HTMLCanvasElement.prototype.toBlob = callback => callback(null);
    Object.defineProperty(navigator, 'share', { configurable: true,
      value: data => { window.__sharedText = data.text; return Promise.resolve(); } });
  });
  await page.locator('#regpop-share').click();
  await page.waitForFunction(() => typeof window.__sharedText === 'string');
  return page.evaluate(() => ({ text: window.__sharedText, card: window.__cardText.join('\n') }));
}
function safeRegistrationShare(share, privatePeople) {
  return share.text.includes('User ID: ') && share.card.includes('User ID')
    && !share.text.includes('Sponsor:') && !share.card.includes('Sponsor')
    && !share.text.includes('undefined') && hiddenFrom(share.text + '\n' + share.card, privatePeople);
}

try {
  const root = await one('SELECT id,username,password,path,depth FROM users WHERE placement_id IS NULL ORDER BY id LIMIT 1');
  if (!root) throw new Error('Seed the disposable test database before running this test.');
  // Independent graphs: the viewer's placement parent later becomes their
  // direct referral, while their sponsor is placed inside their own tree.
  const parent = await insertUser('P', 'Private Parent ' + suffix, root.id, root, 'L', root.password, '9100000001');
  const oldParent = { ...parent }; // text saved before this current upline changed contact details
  const outsideSponsor = await insertUser('S', 'Private Sponsor ' + suffix, root.id, root, 'R', root.password, '9100000002');
  const former = await insertUser('F', 'Former Upline ' + suffix, root.id, outsideSponsor, 'R', root.password, '9100000008');
  const viewer = await insertUser('V', 'Viewer Fixture ' + suffix, former.id, former, 'L', root.password, '9100000003');
  // Simulate a previous placement/sponsor that is no longer inferable from
  // the current tree. The application does not retain full move history.
  viewer.path = parent.path + viewer.id + '/'; viewer.depth = Number(parent.depth) + 1;
  await db.query('UPDATE users SET placement_id=?,sponsor_id=?,path=?,depth=? WHERE id=?',
    [parent.id, outsideSponsor.id, viewer.path, viewer.depth, viewer.id]);
  const child = await insertUser('C', 'Visible Child ' + suffix, root.id, viewer, 'L', root.password, '9100000004');
  const cross = await insertUser('X', 'Private Crosslink ' + suffix, outsideSponsor.id, viewer, 'R', root.password, '9100000005');
  const descendant = await insertUser('D', 'Visible Descendant ' + suffix, child.id, cross, 'L', root.password, '9100000006');
  const direct = await insertUser('O', 'Visible Direct ' + suffix, viewer.id, outsideSponsor, 'L', root.password, '9100000007');
  const secondDescendant = await insertUser('E', 'Second Descendant ' + suffix, child.id, cross, 'R', root.password, '9100000010');
  const privateChain = await insertUser('N', 'Private Chain ' + suffix, outsideSponsor.id, child, 'L', root.password, '9100000011');
  const privateLeaf = await insertUser('T', 'Private Leaf ' + suffix, outsideSponsor.id, privateChain, 'L', root.password, '9100000012');
  // The viewer's sponsor chain contains cross-linked nodes with two children,
  // one child and no children, exercising each tree rendering branch.
  await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [cross.id, viewer.id]);
  await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [privateChain.id, cross.id]);
  await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [privateLeaf.id, privateChain.id]);
  await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [viewer.id, parent.id]);
  parent.full_name = 'Renamed Parent ' + suffix; parent.email = prefix.toLowerCase() + 'new@example.test'; parent.mobile = '9100000009';
  await db.query('UPDATE users SET full_name=?,email=?,mobile=? WHERE id=?', [parent.full_name, parent.email, parent.mobile, parent.id]);
  const privatePeople = [parent, outsideSponsor, cross, privateChain, privateLeaf];
  const historicPeople = [...privatePeople, oldParent, former];
  const note = `Legacy ${parent.username.toLowerCase()} / ${oldParent.full_name} / ${oldParent.email} / ${oldParent.mobile}; ${former.username}; ${cross.username}; downline ${child.username}`;
  await db.query("INSERT INTO commissions (user_id,type,amount,bv,note,status,created_at) VALUES (?,'other',12.34,0,?,'credited',NOW())", [viewer.id, note]);
  await db.query("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,note,created_at) VALUES (?,'credit',12.34,12.34,'admin',?,NOW())", [viewer.id, note]);
  const systemNote = 'Personally sponsored member ' + child.username + ' completed joining BV';
  await db.query("INSERT INTO commissions (user_id,type,amount,bv,note,status,created_at) VALUES (?,'sponsor',1,0,?,'credited','2025-01-01 12:00:00')", [viewer.id, systemNote]);
  await db.query("INSERT INTO wallet_transactions (user_id,type,amount,balance_after,ref_type,note,created_at) VALUES (?,'credit',1,13.34,'commission',?,NOW())", [viewer.id, 'Sponsor income — ' + systemNote]);
  await db.query('UPDATE users SET kyc_remark=? WHERE id=?', [note, viewer.id]);
  const [orderResult] = await db.query("INSERT INTO orders (order_no,user_id,remark,created_at) VALUES (?,?,?,NOW())", [prefix + 'ORD', viewer.id, note]);
  await db.query("INSERT INTO order_items (order_id,product_name,price,mrp,bv,qty,total,total_bv) VALUES (?,'Test item',100,100,10,1,100,10)", [orderResult.insertId]);
  const [payoutResult] = await db.query("INSERT INTO payouts (user_id,request_no,status,reject_reason,created_at) VALUES (?,?,'rejected',?,NOW())", [viewer.id, 'PAY' + suffix, note]);
  const [statement] = await db.query("INSERT INTO payout_statements (run_ts,period_date,created_at) VALUES ('2035-01-07 00:00:00','2035-01-06',NOW())");
  await db.query('INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,payout_done,reason) VALUES (?,?,?,?,?,0,?)',
    [statement.insertId, viewer.id, viewer.username, viewer.full_name, viewer.mobile, note]);
  const [safeStatement] = await db.query("INSERT INTO payout_statements (run_ts,period_date,created_at) VALUES ('2035-01-14 00:00:00','2035-01-13',NOW())");
  const safeReason = 'KYC or bank details are incomplete; income remains unpaid.';
  await db.query('INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,payout_done,reason) VALUES (?,?,?,?,?,0,?)',
    [safeStatement.insertId, viewer.id, viewer.username, viewer.full_name, viewer.mobile, safeReason]);
  const [linkedStatement] = await db.query("INSERT INTO payout_statements (run_ts,period_date,created_at) VALUES ('2035-01-21 00:00:00','2035-01-20',NOW())");
  await db.query('INSERT INTO payout_statement_rows (statement_id,user_id,username,full_name,mobile,payout_done,payout_id) VALUES (?,?,?,?,?,1,?)',
    [linkedStatement.insertId, viewer.id, viewer.username, viewer.full_name, viewer.mobile, payoutResult.insertId]);
  const snapshot = async () => JSON.stringify([await rows('SELECT * FROM commissions ORDER BY id'),
    await rows('SELECT * FROM wallet_transactions ORDER BY id'), await rows('SELECT * FROM payouts ORDER BY id'),
    await rows('SELECT * FROM payout_statements ORDER BY id'), await rows('SELECT * FROM payout_statement_rows ORDER BY id'),
    await rows('SELECT * FROM orders ORDER BY id')]);
  const beforeLedger = await snapshot();

  const launch = process.env.YASH_TEST_CHROMIUM
    ? { executablePath: process.env.YASH_TEST_CHROMIUM, args: ['--no-sandbox'] }
    : { executablePath: await (await import('@sparticuz/chromium')).default.executablePath(),
      args: (await import('@sparticuz/chromium')).default.args.filter(arg => arg !== '--single-process') };
  browser = await playwright.launch({ ...launch, headless: true });
  const makeContext = async options => {
    const context = await browser.newContext({ serviceWorkers: 'block', ...options });
    await context.route('**/*', route => new URL(route.request().url()).origin === parsed.origin ? route.continue() : route.abort());
    return context;
  };
  const mc = await makeContext({ viewport: { width: 1440, height: 900 } });
  const sc = await makeContext({ viewport: { width: 1440, height: 900 } });
  const ac = await makeContext({ viewport: { width: 1440, height: 900 } });
  const mp = await mc.newPage(), sp = await sc.newPage(), ap = await ac.newPage();
  const errors = [];
  for (const page of [mp, sp, ap]) page.on('pageerror', error => errors.push(error.message));
  await login(mp, '/login.php', 'login', viewer.username, 'User@123', 'user/index.php');
  check((await mp.locator('body').innerText()).includes(viewer.username), 'member login proves the website uses the fixture database');

  let html = await body(mp, '/user/index.php');
  check(hiddenFrom(html, privatePeople) && noSponsorFields(html) && html.includes(viewer.username),
    'dashboard shows the member’s own ID without the sponsor ID or name');
  html = await body(mp, '/user/profile.php');
  check(hiddenFrom(html, privatePeople) && noSponsorFields(html) && html.includes(viewer.username),
    'profile omits sponsor and placement-parent identities');
  html = await body(mp, '/user/profile.php?id=' + outsideSponsor.id);
  check(hiddenFrom(html, privatePeople) && noSponsorFields(html),
    'a guessed account parameter cannot expose sponsor details');

  // Relationship changes, blocked sponsors and unusual names must not cause
  // the member dashboard or profile to reveal a sponsor, even on mobile.
  const specialName = '<b>&' + 'LONG'.repeat(24) + '</b>';
  try {
    await db.query("UPDATE users SET full_name=?,status='blocked' WHERE id=?", [specialName, outsideSponsor.id]);
    await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [outsideSponsor.id, viewer.id]);
    await mp.setViewportSize({ width: 320, height: 844 });
    for (const path of ['/user/index.php', '/user/profile.php']) {
      html = await body(mp, path);
      const geometry = await mp.evaluate(() => ({ pageWidth: document.documentElement.scrollWidth, viewport: innerWidth }));
      check(hiddenFrom(html, privatePeople) && noSponsorFields(html) && !html.includes('LONG'.repeat(24)),
        `${path} hides a changed, blocked sponsor with a special-character name`);
      check(geometry.pageWidth <= geometry.viewport, `${path} remains usable at mobile width`);
    }
    await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [parent.id, viewer.id]);
    for (const path of ['/user/index.php', '/user/profile.php']) {
      html = await body(mp, path);
      check(hiddenFrom(html, privatePeople) && noSponsorFields(html),
        `${path} hides the sponsor even when they are also the placement parent`);
    }

    await db.query('UPDATE users SET sponsor_id=NULL WHERE id=?', [viewer.id]);
    for (const path of ['/user/index.php', '/user/profile.php']) {
      html = await body(mp, path);
      check(hiddenFrom(html, privatePeople) && noSponsorFields(html), `${path} handles a member without a sponsor`);
    }
    await db.query('UPDATE users SET sponsor_id=4294967295 WHERE id=?', [viewer.id]);
    for (const path of ['/user/index.php', '/user/profile.php']) {
      html = await body(mp, path);
      check(hiddenFrom(html, privatePeople) && noSponsorFields(html), `${path} handles a missing sponsor record`);
    }
  } finally {
    await db.query('UPDATE users SET sponsor_id=? WHERE id=?', [cross.id, viewer.id]);
    await db.query("UPDATE users SET full_name=?,status='active' WHERE id=?", [outsideSponsor.full_name, outsideSponsor.id]);
    await mp.setViewportSize({ width: 1440, height: 900 });
  }

  const signedOut = await makeContext({});
  for (const path of ['/user/index.php', '/user/profile.php']) {
    const response = await signedOut.request.get(base + path, { maxRedirects: 0 });
    check(response.status() === 302 && response.headers().location.includes('login.php'),
      `${path} still requires member authentication`);
  }
  await signedOut.close();
  const rootContext = await makeContext({});
  const rootPage = await rootContext.newPage();
  await login(rootPage, '/login.php', 'login', root.username, 'User@123', 'user/index.php');
  for (const path of ['/user/index.php', '/user/profile.php']) {
    html = await body(rootPage, path);
    check(noSponsorFields(html) && html.includes(root.username), `${path} shows the root account without sponsor fields`);
  }
  await rootContext.close();

  html = await body(mp, '/user/team.php');
  check(hiddenFrom(html, privatePeople) && await mp.locator('[data-team-member="' + child.id + '"]').count() === 1
    && await mp.locator('[data-team-member="' + descendant.id + '"]').count() === 1
    && (await Promise.all([cross.id, privateChain.id, privateLeaf.id].map(id => mp.locator(`[data-team-member="${id}"]`).count()))).every(n => n === 0)
    && await mp.locator('.team-list-table th').filter({ hasText: 'Sponsor' }).count() === 0,
    'team hides sponsor/upline details and cross-linked ancestors while keeping other downline members');
  html = await body(mp, '/user/team.php?type=direct');
  check(hiddenFrom(html, privatePeople) && await mp.locator('[data-team-member="' + parent.id + '"]').count() === 0
    && await mp.locator('[data-team-member="' + direct.id + '"]').count() === 1,
    'direct referrals retain outside directs but exclude a placement ancestor sponsored by the viewer');

  const visibleTeam = [child, descendant, secondDescendant, direct];
  const teamViews = [['all', child], ['left', child], ['right', descendant], ['direct', direct], ['downline', child]];
  for (const [type, person] of teamViews) {
    html = await body(mp, '/user/team.php?type=' + type);
    const row = mp.locator(`[data-team-member="${person.id}"]`);
    const nameCell = row.locator('td').nth(1);
    check(await row.count() === 1 && (await nameCell.innerText()) === person.full_name
      && await nameCell.locator('br, small').count() === 0
      && visibleTeam.every(member => !html.includes(member.mobile)),
      `My Team ${type} shows the name but omits team mobile numbers from the HTML`);
  }
  await body(mp, '/user/team.php?type=direct');
  const teamHeadings = (await mp.locator('.team-list-table th').allTextContents()).map(text => text.trim());
  check(JSON.stringify(teamHeadings) === JSON.stringify(['User', 'Name', 'Leg relative to you', 'Self BV', 'Status', 'Joined']),
    'all other My Team columns remain available');
  await mp.locator('.dataTables_filter input').fill(direct.mobile);
  await mp.waitForFunction(value => window.jQuery('.team-list-table').DataTable().search() === value, direct.mobile);
  check(await mp.locator(`[data-team-member="${direct.id}"]`).count() === 0,
    'the browser table cannot find a mobile number that is no longer in its rows');
  await mp.locator('.dataTables_filter input').fill(direct.full_name);
  await mp.waitForFunction(value => window.jQuery('.team-list-table').DataTable().search() === value, direct.full_name);
  check(await mp.locator(`[data-team-member="${direct.id}"]`).count() === 1,
    'the browser table can still search by name');
  await mp.locator('.dataTables_filter input').fill('');
  await mp.waitForFunction(() => window.jQuery('.team-list-table').DataTable().search() === '');
  for (const [label, term] of [['user ID', direct.username], ['name', direct.full_name], ['known mobile number', direct.mobile]]) {
    await mp.locator('#team-search').fill(term);
    await Promise.all([mp.waitForNavigation({ waitUntil: 'domcontentloaded' }), mp.locator('.filter-form button[type=submit]').click()]);
    const foundDirect = mp.locator(`[data-team-member="${direct.id}"]`);
    check(new URL(mp.url()).searchParams.get('type') === 'direct' && await foundDirect.count() === 1
      && (await foundDirect.locator('td').nth(1).innerText()) === direct.full_name
      && !(await foundDirect.innerText()).includes(direct.mobile),
      `page search still finds the member by ${label} without displaying the mobile number`);
  }
  check((await one('SELECT mobile FROM users WHERE id=?', [child.id])).mobile === child.mobile
    && (await one('SELECT mobile FROM users WHERE id=?', [direct.id])).mobile === direct.mobile,
    'viewing My Team does not change saved mobile numbers');

  html = await body(mp, '/user/tree.php');
  check(hiddenFrom(html, privatePeople) && !html.includes('<dt>Upline</dt>') && !html.includes('<dt>Sponsor</dt>')
    && await mp.locator('.t-node.private').count() === 3 && html.includes(descendant.username) && html.includes(secondDescendant.username),
    'tree anonymizes cross-linked ancestors with zero, one or two children without losing visible descendants');
  const privateIds = [cross.id, privateChain.id, privateLeaf.id];
  check((await Promise.all(privateIds.map(id => mp.locator(`[data-id="${id}"], [data-parent="${id}"]`).count()))).every(n => n === 0)
    && await mp.locator('[data-id^="private-"]').count() === 3
    && await mp.locator('.private-slot a').count() === 0,
    'private tree node identifiers and add links do not expose hidden member IDs');
  await mp.waitForFunction(() => document.querySelectorAll('svg.tree-lines path').length > 0);
  const connectors = await mp.evaluate(({ viewerId, descendantId }) => {
    const tree = document.querySelector('.tree[data-tree-lines]');
    const descendant = tree.querySelector('li[data-id="' + descendantId + '"]');
    const hidden = tree.querySelector('li[data-id="' + descendant.dataset.parent + '"]');
    const ids = new Set([...tree.querySelectorAll('li[data-id]')].map(li => li.dataset.id));
    const linked = [...tree.querySelectorAll('[data-parent]')].filter(el => ids.has(el.dataset.parent));
    return { privateParent: hidden.dataset.parent, childParent: descendant.dataset.parent, hiddenKey: hidden.dataset.id,
      expected: linked.length, drawn: tree.querySelectorAll('svg.tree-lines path').length, viewerId: String(viewerId) };
  }, { viewerId: viewer.id, descendantId: descendant.id });
  check(connectors.privateParent === connectors.viewerId && connectors.childParent === connectors.hiddenKey
    && connectors.drawn === connectors.expected, 'anonymous nodes still have correctly connected SVG tree lines');
  await mp.locator('.t-node.root .t-pill').click();
  check(await mp.locator('.tree-popup').isVisible() && !(await mp.locator('.tree-popup').innerText()).includes('Upline'),
    'opening a member tooltip does not reveal an upline');
  html = await body(mp, '/user/tree.php?root=' + child.id);
  check(hiddenFrom(html, privatePeople) && html.includes('viewing: ' + child.username), 'downline subtree navigation remains available without relationship details');
  for (const person of [cross, privateChain, privateLeaf]) {
    html = await body(mp, '/user/tree.php?root=' + person.id);
    check(hiddenFrom(html, privatePeople) && html.includes('viewing: ' + viewer.username), 'a guessed cross-linked upline cannot be opened as a tree root');
  }

  for (const path of ['/user/index.php', '/user/earnings.php', '/user/wallet.php', '/user/kyc.php',
    '/user/order_view.php?id=' + orderResult.insertId, '/user/payout.php', '/user/payout-balance.php',
    '/user/receipt.php?statement=' + statement.insertId, '/user/receipt.php?statement=' + linkedStatement.insertId]) {
    html = await body(mp, path);
    check(hiddenFrom(html, historicPeople) && !html.includes(note) && html.includes('Details available from support.'),
      `${path} omits arbitrary text that can identify current, renamed or former uplines`);
  }
  html = await body(mp, '/user/earnings.php');
  check(html.includes('A personally sponsored member completed joining BV.') && !html.includes(systemNote),
    'known commission notes keep a useful non-identifying summary');
  html = await body(mp, '/user/wallet.php');
  check(html.includes('A personally sponsored member completed joining BV.') && !html.includes(systemNote),
    'wallet commission notes use the same non-identifying summary');
  for (const path of ['/user/payout.php', '/user/payout-balance.php', '/user/receipt.php?statement=' + safeStatement.insertId]) {
    html = await body(mp, path);
    check(html.includes(safeReason), `${path} retains actionable fixed system payout reasons`);
  }
  for (const path of ['/user/shop.php', '/user/cart.php', '/user/orders.php', '/user/plan.php',
    '/user/payout-rewards.php', '/user/password.php', '/user/add-member.php']) {
    html = await body(mp, path);
    check(hiddenFrom(html, privatePeople) && !html.includes(root.username), `${path} omits current upline identities`);
  }
  for (const path of ['/user/invoice.php?id=' + orderResult.insertId + '&ajax=1',
    '/user/payout-statement.php?kind=incentive&from=2024-12-29&to=2025-01-04&ajax=1']) {
    html = await body(mp, path);
    check(hiddenFrom(html, historicPeople), `${path} fragment has no upline details`);
    const pdf = await mc.request.get(base + path.replace('ajax=1', 'pdf=1'));
    const pdfBody = (await pdf.body()).toString('latin1');
    check(pdf.status() === 200 && pdf.headers()['content-type'].includes('application/pdf')
      && pdfBody.startsWith('%PDF-') && pdfBody.includes(viewer.username) && hiddenFrom(pdfBody, historicPeople),
      `${path} PDF contains the member's own ID but no upline details`);
  }
  check(await snapshot() === beforeLedger,
    'viewing protected pages does not rewrite commissions, wallets, payouts, statements or orders');

  const noJs = await makeContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
  await noJs.addCookies(await mc.cookies());
  const np = await noJs.newPage();
  for (const path of ['/user/index.php', '/user/profile.php', '/user/team.php', '/user/tree.php']) {
    html = await body(np, path);
    check(hiddenFrom(html, privatePeople) && noSponsorFields(html) && !html.includes('<dt>Upline</dt>'),
      `${path} hides sponsor and upline details without JavaScript at mobile size`);
  }
  for (const [type, person] of teamViews) {
    html = await body(np, '/user/team.php?type=' + type);
    const nameCell = np.locator(`[data-team-member="${person.id}"] td`).nth(1);
    check((await nameCell.innerText()) === person.full_name && visibleTeam.every(member => !html.includes(member.mobile)),
      `My Team ${type} omits mobile numbers without JavaScript`);
  }
  await body(np, '/user/team.php?type=direct');
  await np.locator('#team-search').fill(direct.mobile);
  await Promise.all([np.waitForNavigation({ waitUntil: 'domcontentloaded' }), np.locator('.filter-form button[type=submit]').click()]);
  const noJsResult = np.locator(`[data-team-member="${direct.id}"]`);
  check((await noJsResult.locator('td').nth(1).innerText()) === direct.full_name
    && !(await noJsResult.innerText()).includes(direct.mobile),
    'search by known mobile still works without JavaScript and does not display it in the result row');

  const lookup = (context, value) => context.request.get(base + '/api.php?action=sponsor&sid=' + encodeURIComponent(value));
  for (const person of [parent, cross]) {
    for (const value of [person.id, person.username, person.email]) {
      const result = await lookup(mc, value);
      check(JSON.stringify(await result.json()) === JSON.stringify({ found: true }) && result.headers()['cache-control'].includes('no-store'),
        'member sponsor validation does not reveal an upline name or translate an ID/email into a username');
    }
  }
  const guest = await makeContext({});
  check(JSON.stringify(await (await lookup(guest, parent.id)).json()) === JSON.stringify({ found: true }),
    'guest sponsor validation does not disclose identities');
  let response = await mc.request.get(base + '/superadmin/user_view.php?id=' + viewer.id, { maxRedirects: 0 });
  check(response.status() === 302 && response.headers().location.includes('login.php'), 'a member cannot open the superadmin relationship view');
  await login(ap, '/admin/login.php', 'username', 'admin', 'Admin@123', 'admin/index.php');
  response = await ac.request.get(base + '/superadmin/tree.php?root=' + viewer.id, { maxRedirects: 0 });
  check(response.status() === 302 && response.headers().location.includes('login.php'), 'a CMS admin cannot open the superadmin network tree');
  check(JSON.stringify(await (await lookup(ac, parent.id)).json()) === JSON.stringify({ found: true }),
    'CMS admin sponsor validation does not expose identities');
  await login(sp, '/superadmin/login.php', 'username', 'superadmin', 'Super@123', 'superadmin/index.php');
  const superLookup = await (await lookup(sc, parent.id)).json();
  check(superLookup.found && superLookup.name.includes(parent.username) && superLookup.name.includes(parent.full_name),
    'active superadmin sponsor lookup retains the name and member ID');
  await db.query("UPDATE admins SET status='blocked' WHERE username='superadmin' AND role='superadmin'");
  try {
    check(JSON.stringify(await (await lookup(sc, parent.id)).json()) === JSON.stringify({ found: true }),
      'a blocked superadmin session cannot retrieve relationship identities');
  } finally {
    await db.query("UPDATE admins SET status='active' WHERE username='superadmin' AND role='superadmin'");
  }
  html = await body(sp, '/superadmin/user_view.php?id=' + viewer.id);
  check(html.includes(parent.username) && html.includes(cross.username) && html.includes(cross.full_name) && html.includes(former.username),
    'superadmin member details retain current relationships and unmodified historical KYC notes');
  check(html.includes(viewer.mobile), 'superadmin member details still display the saved mobile number');
  const embeddedTip = await sp.locator('.t-node.root .t-tip').first().textContent();
  check(embeddedTip.includes('Sponsor') && embeddedTip.includes(cross.username)
    && embeddedTip.includes('Upline') && embeddedTip.includes(parent.username),
    'the embedded superadmin genealogy also displays the real relationship details');
  for (const path of ['/superadmin/commissions.php?q=' + viewer.username, '/superadmin/wallets.php?q=' + viewer.username,
    '/superadmin/order_view.php?id=' + orderResult.insertId]) {
    html = await body(sp, path);
    check(html.includes(former.username) && html.includes(oldParent.full_name), `${path} retains the original historical note for superadmin review`);
  }
  await body(sp, '/superadmin/tree.php?root=' + viewer.id);
  const rootTip = await sp.locator('.t-node.root .t-tip').first().textContent();
  check(rootTip.includes('Sponsor') && rootTip.includes(cross.username) && rootTip.includes('Upline') && rootTip.includes(parent.username),
    'superadmin tree shows the real sponsor and placement parent even when re-rooted');
  check(await sp.locator(`[data-id="${cross.id}"] .t-id`).first().textContent() === cross.username,
    'superadmin can still inspect the cross-linked member in the tree');

  const mixed = await makeContext({});
  const mixPage = await mixed.newPage();
  await login(mixPage, '/login.php', 'login', viewer.username, 'User@123', 'user/index.php');
  await login(mixPage, '/superadmin/login.php', 'username', 'superadmin', 'Super@123', 'superadmin/index.php');
  for (const path of ['/user/index.php', '/user/profile.php', '/user/team.php', '/user/tree.php']) {
    html = await body(mixPage, path);
    check(hiddenFrom(html, privatePeople) && noSponsorFields(html),
      `${path} stays private even when the browser also has a superadmin session`);
  }

  response = await mc.request.get(base + '/user/add-member.php?ref=' + cross.username + '&leg=R', { maxRedirects: 0 });
  check(response.status() === 302, 'a guessed upline cannot be used as a selected member-panel position');
  const selectedUrl = '/user/add-member.php?ref=' + child.username + '&leg=R';
  html = await body(mp, selectedUrl);
  check(hiddenFrom(html, privatePeople) && await mp.locator('[name=sponsor]').count() === 0
    && !html.includes('Sponsor / Parent ID'), 'member registration does not render sponsor or parent IDs');
  let token = await formToken(mp);
  response = await postRegistration(mc, selectedUrl, token, 'Tree Registration ' + suffix, { sponsor: parent.username });
  const treeMember = await one('SELECT id,sponsor_id,placement_id FROM users WHERE full_name=?', ['Tree Registration ' + suffix]);
  check(response.status() === 302 && treeMember && Number(treeMember.sponsor_id) === child.id && Number(treeMember.placement_id) === child.id,
    'tree registration preserves its selected position and ignores a forged sponsor');
  html = await body(mp, '/user/add-member.php');
  check(html.includes('Registration') && await mp.locator('#regpop-overlay .regpop-row').filter({ hasText: /^Sponsor/ }).count() === 0
    && !html.includes(child.username), 'member registration success and share data do not reveal the selected sponsor');
  check(safeRegistrationShare(await registrationShare(mp), [child]),
    'member image card and text-share fallback both omit the selected sponsor');

  token = await formToken(mp);
  response = await postRegistration(mc, '/user/add-member.php', token, 'Sidebar Registration ' + suffix, { sponsor: cross.username, leg: 'L' });
  const sidebarMember = await one('SELECT id,sponsor_id,path FROM users WHERE full_name=?', ['Sidebar Registration ' + suffix]);
  check(response.status() === 302 && sidebarMember && Number(sidebarMember.sponsor_id) === viewer.id && sidebarMember.path.startsWith(viewer.path),
    'sidebar registration still uses the logged-in member and cannot be redirected by a forged sponsor');
  await body(mp, '/user/add-member.php'); // consume popup

  await body(sp, '/superadmin/add-member.php');
  await sp.locator('#sponsor').fill(parent.username);
  await sp.waitForFunction(name => document.querySelector('#sponsor_name').textContent.includes(name), parent.full_name);
  check((await sp.locator('#sponsor_name').innerText()).includes(parent.username), 'superadmin registration lookup continues to display the selected sponsor');
  token = await formToken(sp);
  response = await postRegistration(sc, '/superadmin/add-member.php', token, 'Admin Registration ' + suffix, { sponsor: parent.username });
  const adminMember = await one('SELECT id,sponsor_id FROM users WHERE full_name=?', ['Admin Registration ' + suffix]);
  check(response.status() === 302 && adminMember && Number(adminMember.sponsor_id) === parent.id,
    'superadmin registration can still select the real sponsor');
  html = await body(sp, '/superadmin/add-member.php');
  const popup = sp.locator('#regpop-overlay');
  const regJson = html.match(/var REG = (\{[^;]+\});/)?.[1];
  check((await popup.innerText()).includes(parent.username) && (await popup.innerText()).includes('Sponsor')
    && regJson && !Object.prototype.hasOwnProperty.call(JSON.parse(regJson), 'sponsor'),
    'superadmin popup retains sponsor details, but the share-card data does not disclose them');
  check(safeRegistrationShare(await registrationShare(sp), [parent]),
    'superadmin image card and text-share fallback both omit the selected sponsor');

  const pub = await makeContext({}); const pp = await pub.newPage();
  await body(pp, '/register.php?ref=' + cross.username);
  await pp.locator('#sponsor').fill(cross.username);
  await pp.waitForFunction(() => document.querySelector('#sponsor_name').textContent.includes('Sponsor verified'));
  check(!(await pp.locator('#sponsor_name').innerText()).includes(cross.full_name),
    'public registration verifies a sponsor without looking up their identity');
  token = await formToken(pp);
  response = await postRegistration(pub, '/register.php?ref=' + cross.username, token, 'Public Registration ' + suffix,
    { sponsor: cross.username, terms: 'on' });
  const publicMember = await one('SELECT id,username,sponsor_id,placement_id FROM users WHERE full_name=?', ['Public Registration ' + suffix]);
  check(response.status() === 302 && publicMember && Number(publicMember.sponsor_id) === cross.id,
    'public referral registration still uses the supplied sponsor');
  html = await body(pp, '/register.php');
  check(await pp.locator('#regpop-overlay .regpop-row').filter({ hasText: /^Sponsor/ }).count() === 0
    && !html.includes(cross.username), 'public registration success and share data omit sponsor identity');
  check(safeRegistrationShare(await registrationShare(pp), [cross]),
    'public image card and text-share fallback both omit the selected sponsor');
  const newMemberContext = await makeContext({}); const newMemberPage = await newMemberContext.newPage();
  await login(newMemberPage, '/login.php', 'login', publicMember.username, publicMember.username, 'user/index.php');
  const newParent = await one('SELECT username,full_name,email,mobile FROM users WHERE id=?', [publicMember.placement_id]);
  for (const path of ['/user/index.php', '/user/profile.php']) {
    html = await body(newMemberPage, path);
    check(html.includes(publicMember.username) && hiddenFrom(html, [cross, newParent]) && noSponsorFields(html),
      `${path} hides sponsor and placement-parent identities for a newly registered member`);
  }
  response = await newMemberContext.request.get(base + '/user/invoice.php?id=' + orderResult.insertId + '&ajax=1');
  check(response.status() === 404, 'a different member cannot read the fixture invoice');

  check(errors.length === 0, 'no browser JavaScript errors occurred');
  console.log(`Passed ${checks} member upline privacy checks.`);
} finally {
  if (browser) await browser.close();
  await db.end();
}
