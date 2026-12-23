// Release smoke suite — green, or no release.
// Runs against WordPress Playground with the plugin active and a /groups/ page
// seeded with the [cc_groups] shortcode (tests/blueprint.json).
// No Planning Center credentials are configured, so the plugin must degrade
// gracefully — silence for visitors, a friendly notice for admins, never a fatal.
const { test, expect } = require('@playwright/test');

// PHP problems surface as text in the page body, not HTTP errors.
const PHP_ERRORS = /Fatal error|Parse error|Warning: |Notice: |Deprecated: /;

async function expectClean(page) {
  const body = await page.locator('body').innerText();
  expect(body).not.toMatch(PHP_ERRORS);
}

test.describe('Public pages', () => {
  test('front page renders without PHP errors', async ({ page }) => {
    await page.goto('/');
    await expectClean(page);
  });

  test('shortcode page renders without PHP errors and registers shortcodes', async ({ page }) => {
    await page.goto('/?pagename=groups');
    await expectClean(page);
    const body = await page.locator('body').innerText();
    // Raw shortcode text in output means the shortcode failed to register.
    expect(body).not.toContain('[cc_group');
  });
});

test.describe('Admin pages', () => {
  test('settings page renders without PHP errors', async ({ page }) => {
    await page.goto('/wp-admin/options-general.php?page=ccgrp-settings');
    // Playground --login auto-authenticates as admin; if we ended up on a
    // login form, auth is broken and every admin assertion is meaningless.
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    const body = await page.locator('body').innerText();
    expect(body).toContain('Planning Center Groups');
  });

  test('settings page offers the connection test and API inspector', async ({ page }) => {
    await page.goto('/wp-admin/options-general.php?page=ccgrp-settings');
    await expect(page.locator('button[name="ccgrp_test"]')).toBeVisible();
    await expect(page.locator('button[name="ccgrp_inspect"]')).toBeVisible();
  });

  test('connection test fails gracefully with no credentials', async ({ page }) => {
    // The failure path matters more than the success path: a church with a typo
    // in their token must get a readable message, not a stack trace.
    await page.goto('/wp-admin/options-general.php?page=ccgrp-settings');
    await page.locator('button[name="ccgrp_test"]').click();
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
  });

  test('plugins screen renders with the plugin active', async ({ page }) => {
    await page.goto('/wp-admin/plugins.php');
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    const body = await page.locator('body').innerText();
    expect(body).toContain('Planning Center Groups');
  });
});

// Planning Center's sign-in is faked by mu-plugins/smoke-oauth.php. Each test stands
// in for Planning Center and comms.church: it reads where the plugin sends the admin,
// then comes back the way comms.church would.
test.describe.serial('Connect to Planning Center', () => {
  const SETTINGS = '/wp-admin/options-general.php?page=ccgrp-settings';
  const card = (page) => page.locator('.ccgrp-connection');

  async function startConnecting(page) {
    await page.goto(SETTINGS);
    const href = await card(page).getByRole('link', { name: /^(Connect|Reconnect) to Planning Center$/ }).getAttribute('href');
    const res = await page.request.get(href, { maxRedirects: 0 });
    expect(res.status()).toBe(302);
    const sentTo = new URL(res.headers().location);
    const state = JSON.parse(Buffer.from(sentTo.searchParams.get('state'), 'base64url').toString());
    return { sentTo, state };
  }

  async function comeBack(page, state, params) {
    const back = new URL(state.r);
    for (const [k, v] of Object.entries({ n: state.n, ...params })) back.searchParams.set(k, v);
    await page.goto(back.href);
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
  }

  async function connect(page, kind) {
    const { sentTo, state } = await startConnecting(page);
    await comeBack(page, state, { code: `${kind}.${sentTo.searchParams.get('code_challenge')}` });
  }

  async function disconnect(page) {
    await page.goto(SETTINGS);
    // Followed rather than clicked: the test browser can stop drawing after a form post.
    await page.goto(await card(page).getByRole('link', { name: 'Disconnect', exact: true }).evaluate((a) => a.href));
    await expect(card(page)).toContainText('Connect to Planning Center');
  }

  test('Connect sends the admin to Planning Center with nothing secret', async ({ page }) => {
    const { sentTo, state } = await startConnecting(page);
    expect(sentTo.origin + sentTo.pathname).toBe('https://api.planningcenteronline.com/oauth/authorize');
    const q = Object.fromEntries(sentTo.searchParams);
    expect(q).toMatchObject({
      client_id: 'smoke-client', response_type: 'code', code_challenge_method: 'S256',
      redirect_uri: 'https://relay.example/pco-connect/', scope: 'openid groups',
    });
    expect(q.code_challenge).toMatch(/^[\w-]{43}$/);
    expect(sentTo.href).not.toContain('secret');
    // comms.church refuses anything that isn't shaped exactly like this.
    expect(state.r).toMatch(/\/wp-admin\/admin-post\.php\?action=ccgrp_oauth_return$/);
    expect(state.n).toMatch(/^[\w-]{16,128}$/);
  });

  test('ignores an approval this admin did not start', async ({ page }) => {
    const { sentTo, state } = await startConnecting(page);
    await comeBack(page, { ...state, n: 'x'.repeat(32) }, { code: `good.${sentTo.searchParams.get('code_challenge')}` });
    await expect(page.locator('.notice-warning', { hasText: 'expired' })).toBeVisible();
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  test('saying no at Planning Center connects nothing', async ({ page }) => {
    const { state } = await startConnecting(page);
    await comeBack(page, state, { error: 'denied' });
    await expect(page.locator('.notice-warning', { hasText: "wasn't connected" })).toBeVisible();
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  test('refuses someone without access, and says to what', async ({ page }) => {
    await connect(page, 'noaccess');
    await expect(page.locator('.notice-warning', { hasText: 'Not connected' })).toContainText("doesn't have access to Groups");
    await expect(card(page)).toContainText('Connect to Planning Center');
  });

  test('stays hidden when there is no app to connect with', async ({ page }) => {
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await expect(page.locator('#ccgrp_app_id')).toBeVisible();
    await expect(card(page)).toHaveCount(0);
  });

  test('connects, replaces the pasted token, and shows live data', async ({ page }) => {
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await page.locator('#ccgrp_app_id').fill('old-id');
    await page.locator('#ccgrp_secret').fill('old-secret');
    await page.locator('#ccgrp_secret').evaluate((el) => el.form.requestSubmit());
    await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    await page.goto(SETTINGS);
    await expect(card(page)).toContainText('still uses the Personal Access Token');

    await connect(page, 'good');
    await expect(card(page)).toContainText('Connected to Smoke Church by Pat Smith.');
    await expect(page.locator('#ccgrp_app_id')).toHaveCount(0);
    await page.goto('/?pagename=groups');
    await expectClean(page);
    await expect(page.locator('body')).toContainText('Young Adults');
    // Planning Center's private groups stay private.
    await expect(page.locator('body')).not.toContainText('Grief Care');
    // Meeting places are off unless a page asks for them, and leaders' emails never show.
    await expect(page.locator('body')).toContainText('Tuesday Bible Study');
    await expect(page.locator('body')).not.toContainText('Main Campus');
    expect((await page.content()).toLowerCase()).not.toContain('main campus'); // nor in the page source
    await expect(page.locator('body')).not.toContainText('Smith Home');
    expect(await page.content()).not.toContain('leader@smoke.example');
    // Asked for, a place shows only when the leader made it exact: never a home set to approximate.
    await page.goto('/?pagename=groups-with-places');
    await expectClean(page);
    await expect(page.locator('body')).toContainText('Main Campus');
    await expect(page.locator('body')).not.toContainText('Smith Home');
    await expect(page.locator('body')).not.toContainText('123 Elm');

    // The editor's group picker leaves private groups out too: contributors can open it.
    await page.goto('/wp-admin/post-new.php');
    const offered = await page.evaluate(() => window.CCGRPBlocks.groups.map((g) => g.name));
    expect(offered).toContain('Young Adults');
    expect(offered.join()).not.toContain('Grief Care');

    // Saving the settings that are left doesn't disturb the connection.
    await page.goto(SETTINGS);
    await page.locator('[name="ccgrp_cache_ttl"]').evaluate((el) => el.form.requestSubmit());
    await expect(page.locator('#setting-error-settings_updated')).toBeVisible();
    await expect(card(page)).toContainText('Connected to Smoke Church');

    await page.goto('/wp-admin/options.php');
    const saved = await page.locator('[name="ccgrp_oauth"]').inputValue();
    expect(saved.length).toBeGreaterThan(40);
    expect(saved + Buffer.from(saved, 'base64').toString('latin1')).not.toMatch(/good|renewable|Smoke Church/);

    await disconnect(page);
    await page.goto(`${SETTINGS}&smoke_no_oauth=1`);
    await expect(page.locator('#ccgrp_app_id')).toHaveValue('');
  });

  for (const [kind, label] of [['expired', 'has expired'], ['cutoff', 'was ended early']]) {
    test(`renews by itself when its access ${label}`, async ({ page }) => {
      await connect(page, kind);
      await page.goto(SETTINGS);
      await page.locator('[name="ccgrp_test"]').first().evaluate((el) => el.form.requestSubmit(el.form.querySelector('button, [type=submit]')));
      await expect(page.locator('.notice-success', { hasText: /^\s*Connected\b/ })).toBeVisible();
      await expect(card(page)).toContainText('Connected to Smoke Church');
      await disconnect(page);
    });
  }

  test('warns everywhere when it can no longer renew', async ({ page }) => {
    await connect(page, 'revoked');
    await page.goto('/?pagename=groups');
    await expectClean(page);
    await page.goto('/wp-admin/index.php');
    await expect(page.locator('.ccgrp-oauth-lost')).toContainText('have stopped updating');

    await connect(page, 'good');
    await expect(card(page)).toContainText('Connected to Smoke Church');
    await page.goto('/wp-admin/index.php');
    await expect(page.locator('.ccgrp-oauth-lost')).toHaveCount(0);
    await disconnect(page);
  });
});

test.describe('Updates', () => {
  test('a new version is offered by the check WordPress runs in the background', async ({ request }) => {
    const check = async (latest) => (await request.get(`/?smoke_update_check=${latest}`)).json();
    expect(await check('99.0.0')).toEqual({ offered: '99.0.0', package: 'https://example.com/comms-church-groups.zip', current: false });
    expect(await check('0.0.1')).toEqual({ offered: null, package: null, current: true });
  });
});

test.describe.serial('A copied or deleted site', () => {
  const ask = async (request, what) => (await request.get(`/?smoke_connection=${what}`)).json();
  test.afterAll(async ({ playwright, baseURL }) => {
    const request = await playwright.request.newContext({ baseURL });
    await ask(request, 'restore');
    await request.dispose();
  });

  test("a copy doesn't use, renew or cancel the original site's connection", async ({ request }) => {
    const r = await ask(request, 'copy');
    const works = { status: 'connected', token: 'new', calls: ['token'] };
    expect(r.here).toEqual(works);
    expect(r.www).toEqual(works); // same site, only https and www
    expect(r.copy).toEqual({ status: 'lost', token: null, calls: [] });
    expect(r.back).toEqual(works);
  });

  test('deleting the plugin cancels its access and leaves no keys behind', async ({ request }) => {
    expect(await ask(request, 'seed')).toBe('seeded');
    expect(await ask(request, 'uninstall')).toEqual({ loaded: false, calls: ['revoke'], left: [] });
    expect(await ask(request, 'restore')).toBe('restored');
    // Deleting it from a copy must not cut off the original.
    expect(await ask(request, 'seed')).toBe('seeded');
    expect(await ask(request, 'uninstall_copy')).toEqual({ loaded: false, calls: [], left: [] });
  });
});

test("after switching churches, an outage doesn't bring back the last church's data", async ({ request }) => {
  const r = await (await request.get('/?smoke_cache=1')).json();
  expect(r).toEqual({ cleared: ['First Church'], switched: null, expired_rows: 0 });
});
