// Browser smoke test: run through tests/e2e/run.sh, which prepares the server.
const { chromium } = require('playwright');
const fs = require('fs');
const S = process.argv[2], B = process.env.CRVIDEO_BASE_URL;
const expect = (ok, what) => { if (!ok) throw new Error('Failed: ' + what); console.log('ok ' + what); };
(async () => {
  const browser = await chromium.launch({ args: ['--autoplay-policy=no-user-gesture-required'] });
  const errors = [];
  const newPage = async () => {
    const ctx = await browser.newContext({ viewport: { width: 1100, height: 900 } });
    await ctx.route((url) => url.origin !== new URL(B).origin, (r) => r.abort());
    const p = await ctx.newPage();
    p.on('pageerror', (e) => errors.push(e.message));
    return p;
  };
  const p = await newPage();
  const submit = async (heading, values) => {
    const form = p.locator('form', { has: p.getByRole('heading', { name: heading, exact: true }) });
    for (const [label, v] of Object.entries(values)) {
      const c = form.getByLabel(label, { exact: true });
      const tag = await c.evaluate((n) => n.type);
      if (tag === 'checkbox') await c.check(); else if (tag === 'select-one') await c.selectOption(v); else await c.fill(v);
    }
    await form.locator('button[type=submit]').click();
  };
  const status = (re) => p.locator('#status').filter({ hasText: re }).waitFor();
  const PW = 'Password (10 characters or more)';
  await p.goto(B + '/account/');
  await submit('Create a broadcaster account', { 'Your name': 'Ada', Email: 'ada@example.test', [PW]: 'correct horse battery' });
  await status(/Check your email/);
  const mail = JSON.parse(fs.readFileSync(S + '/data/mail/outbox.log', 'utf8').trim().split('\n').pop());
  await p.goto('about:blank');
  await p.goto(mail.text.match(/http:\S+#verify=\w+/)[0]);
  await submit('Confirm your email', { 'The password you chose when signing up': 'correct horse battery' });
  await status(/verified/);
  await submit('Sign in', { Email: 'ada@example.test', Password: 'correct horse battery' });
  await submit('Start broadcasting', { 'Organization or station name': '<img src=x onerror=alert(1)> Station' });
  await submit('New channel', { 'Channel name': 'Night Owl' });
  await p.getByRole('button', { name: 'Manage' }).click();
  await submit('Add a video', { Title: 'Test Pattern', 'YouTube, .mp4, .webm, .m3u8 or .mpd URL, or a subscription title link': B + '/cache/e2e-test.webm', 'Length in seconds': '60', 'I have the right to broadcast this video': true });
  await status(/Video added/);
  await p.getByRole('button', { name: 'Publish' }).click();
  await status(/Published/);
  await submit('Visibility', { 'Who can watch': 'unlisted' });
  await status(/Visibility saved/);
  await p.getByRole('button', { name: 'Manage' }).click();
  await p.locator('code').first().waitFor();
  const link = await p.locator('code').first().textContent();

  const v = await newPage();
  await v.goto(link);
  await v.waitForFunction(() => {
    const find = (root) => { for (const n of root.querySelectorAll('*')) { if (n.tagName === 'VIDEO' && n.currentTime > 0.5 && n.videoWidth && n.currentSrc.includes('e2e-test')) return n; const f = n.shadowRoot && find(n.shadowRoot); if (f) return f; } };
    return !!find(document);
  }, null, { timeout: 30000 });
  expect(true, 'anonymous viewer plays an unlisted channel');
  expect((await v.context().cookies()).length === 0, 'anonymous viewing sets no cookie');

  await v.goto(B + '/channels/lineup.html');
  await v.locator('#mine .row').first().waitFor();
  const first = await v.locator('#mine .row span').first().textContent();
  await v.getByRole('button', { name: /^Move .* down$/ }).first().click();
  await v.locator('#status', { hasText: 'Moved' }).waitFor();
  expect((await v.locator('#mine .row span').first().textContent()) !== first, 'lineup reorders');
  await v.goto(B + '/channels/index.html');
  await v.locator('#preview:not([hidden])').waitFor();
  expect(true, 'guide loads with the custom lineup');

  await v.goto(B + '/legal/report.html');
  await v.getByLabel('Link to the channel').fill(link);
  await v.getByLabel('What is wrong').fill('test report');
  await v.getByLabel('Your name').fill('R');
  await v.getByLabel('Your email').fill('r@example.test');
  await v.locator('[name=good_faith]').check();
  await v.getByRole('button', { name: 'Send report' }).click();
  await v.locator('#status', { hasText: 'reference' }).waitFor();
  expect(true, 'a report can be filed without an account');

  const a = await newPage();
  await a.goto(B + '/scheduler/');
  await a.waitForURL(/account\//, { timeout: 15000 });
  expect(true, 'anonymous operator admin redirects to sign-in');
  await a.goto(B + '/account/');
  const f = a.locator('form', { has: a.getByRole('heading', { name: 'Sign in' }) });
  await f.getByLabel('Email').fill('admin@example.test');
  await f.getByLabel('Password').fill('admin password here');
  await f.locator('button').click();
  await a.getByRole('link', { name: 'Open review console' }).click();
  await a.getByRole('heading', { name: 'Reports' }).waitFor();
  expect((await a.locator('article').count()) >= 1, 'the report reaches the review console');
  for (const t of ['Organizations', 'Health', 'Lineups', 'Accounts', 'Audit']) {
    await a.locator('#tabs').getByRole('button', { name: t }).click();
    await a.locator('#app section').first().waitFor();
  }
  expect(errors.length === 0, 'no page errors ' + errors.join('; '));
  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
