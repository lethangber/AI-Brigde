// Usage: PHP_BINARY=... PLAYWRIGHT_MODULE=... node tests/connect-ui.mjs
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import assert from 'node:assert/strict';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({ channel: 'msedge', headless: true });
try {
  const page = await browser.newPage({ viewport: { width: 1100, height: 1000 } });
  let html = execFileSync(process.env.PHP_BINARY || 'php', ['tests/connect-fixture.php'], { encoding: 'utf8' });
  html = html.replace(/<script src=[^>]+><\/script>/, '');
  assert.doesNotMatch(html, /fixture-only/);
  await page.route('https://example.test/fixture', route => route.fulfill({ contentType: 'text/html', body: html }));
  await page.goto('https://example.test/fixture');
  await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<span data-aib-connections>3</span><span data-aib-connections>3</span>'));
  await page.addStyleTag({ content: readFileSync('ai-bridge/assets/admin.css', 'utf8') });
  await page.addScriptTag({ content: readFileSync('ai-bridge/assets/connect.js', 'utf8') });
  const createUrl = 'https://example.test/wp-admin/admin-post.php';
  const createToken = page.locator('#aib-form-token [type=submit]');
  await page.route(createUrl, route => route.fulfill({ status: 403, json: { success: false, data: 'Access denied.' } }));
  await createToken.click();
  await page.getByText('Access denied.', { exact: true }).waitFor();
  assert.equal(await createToken.isEnabled(), true);
  await page.route(createUrl, route => {
    assert.equal(route.request().method(), 'POST');
    assert.match(route.request().postData(), /ai_bridge_create_token/);
    return route.fulfill({ json: { success: true, data: { method: 'token', header: 'Bearer fixture-only', count: 4 } } });
  });
  await createToken.click();
  await page.locator('#aib-test').waitFor();
  if (process.env.QA_SCREENSHOT) await page.screenshot({ path: process.env.QA_SCREENSHOT, fullPage: true });
  assert.equal(await page.locator('#aib-tools option').count(), 21);
  assert.match(await page.locator('#aib-snippet').innerText(), /fixture-only/);
  assert.equal(await page.evaluate(() => window.AIB_CONNECT.secret), undefined);
  assert.deepEqual(await page.locator('[data-aib-connections]').allTextContents(), ['4', '4']);
  assert.doesNotMatch(await page.locator('#aib-prompt').innerText(), /fixture-only/);
  await page.locator('#aib-tools').selectOption('any');
  assert.match(await page.locator('#aib-snippet').innerText(), /Bearer fixture-only/);
  assert.match(await page.locator('#aib-prompt').innerText(), /REPLACE_LOCALLY/);
  assert.doesNotMatch(await page.locator('#aib-prompt').innerText(), /fixture-only/);
  await page.locator('#aib-tools').selectOption('cursor');
  await page.route('https://example.test/**', route => route.fulfill({ json: { jsonrpc: '2.0', id: 'connection-test', result: {} }, headers: { 'access-control-allow-origin': '*' } }));
  await page.locator('#aib-test').click();
  await page.getByText('Connected. The server accepted your credential.', { exact: true }).waitFor();
  await page.route('https://example.test/**', route => route.fulfill({ status: 401, json: { code: 'ai_bridge_unauthorized' }, headers: { 'access-control-allow-origin': '*' } }));
  await page.locator('#aib-test').click();
  await page.getByText(/Connection refused \(HTTP 401\)/).waitFor();
  assert.equal(await page.locator('#aib-test').isEnabled(), true);
  // Stripped Authorization header auto-detects X-AI-Bridge-Token and switches generated config.
  await page.route('https://example.test/**', route => {
    const alt = route.request().headers()['x-ai-bridge-token'];
    if (alt === 'fixture-only') {
      return route.fulfill({ json: { jsonrpc: '2.0', id: 'connection-test', result: {} }, headers: { 'access-control-allow-origin': '*' } });
    }
    return route.fulfill({ status: 401, json: { code: 'ai_bridge_unauthorized' }, headers: { 'access-control-allow-origin': '*' } });
  });
  await page.locator('#aib-test').click();
  await page.getByText(/Connected via X-AI-Bridge-Token/).waitFor();
  assert.equal(await page.locator('#aib-alt-header').isChecked(), true);
  assert.match(await page.locator('#aib-snippet').innerText(), /"X-AI-Bridge-Token": "fixture-only"/);
  await page.locator('#aib-alt-header').uncheck();
  assert.match(await page.locator('#aib-snippet').innerText(), /"Authorization": "Bearer fixture-only"/);
  await page.locator('[data-method=oauth]').click();
  assert.doesNotMatch(await page.locator('#aib-snippet').innerText(), /fixture-only/);
  assert.doesNotMatch(await page.locator('#aib-prompt').innerText(), /fixture-only/);
  await page.locator('#aib-tools').selectOption('any');
  const universal = await page.locator('#aib-prompt').innerText();
  assert.match(universal, /ai-bridge-example-test[\s\S]*mcp-remote[\s\S]*Claude Code[\s\S]*Cursor/);
  assert.ok(universal.length < 1200, 'Universal prompt stays concise: ' + universal.length);
  assert.equal(await page.locator('#aib-manual-box').isVisible(), false);
  await page.locator('#aib-tools').selectOption('chatgpt');
  assert.equal(await page.locator('[data-method=token]').isVisible(), false);
  assert.equal(await page.locator('#aib-snippet').innerText(), 'https://example.test/wp-json/ai-bridge/v1/mcp');
  await page.locator('#aib-tools').selectOption('cursor');
  await page.locator('[data-method=token]').click();
  await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true }));
  await page.locator('[data-copy=aib-snippet]').click();
  await page.getByText('Text selected — press Ctrl+C / Cmd+C', { exact: true }).waitFor();
  assert.match(await page.evaluate(() => window.getSelection().toString()), /fixture-only/);
  await page.locator('[data-method=app-password]').click();
  await page.route(createUrl, route => route.fulfill({ json: { success: true, data: { method: 'app-password', header: 'Basic fake-password' } } }));
  await page.locator('#aib-form-app-password [type=submit]').click();
  await page.locator('#aib-test').waitFor();
  assert.match(await page.locator('#aib-snippet').innerText(), /Basic fake-password/);
  assert.doesNotMatch(await page.locator('#aib-prompt').innerText(), /fake-password/);
  await page.setViewportSize({ width: 375, height: 900 });
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
  await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
  assert.doesNotMatch(await page.locator('body').textContent(), /fake-password|fixture-only/);
  await page.evaluate(() => { window.AIB_CONNECT.secure = false; });
  await page.locator('[data-method=token]').click();
  assert.equal(await createToken.isVisible(), false);
  console.log('PASS: one-time token and Application Password, prompt privacy, ping, OAuth, clipboard, mobile width');

  const backups = await browser.newPage();
  const backupHtml = execFileSync(process.env.PHP_BINARY || 'php', ['tests/admin-fixture.php', 'backups'], { encoding: 'utf8' });
  let previews = 0;
  await backups.route('**/*', route => {
    if (route.request().url() === createUrl) {
      previews++;
      const body = new URLSearchParams(route.request().postData());
      assert.equal(body.get('action'), 'ai_bridge_preview_backup');
      assert.equal(body.get('_wpnonce'), 'fixture-nonce');
      assert.equal(body.get('id'), '20261123-091500-a1b2c3d4');
      return route.fulfill({ json: { success: true, data: { diff: '- old\n+ <img src=placeholder>' } } });
    }
    return route.fulfill({ contentType: 'text/html', body: backupHtml.replace(/<link[^>]*>/g, '') });
  });
  await backups.goto('https://example.test/backups');
  await backups.addScriptTag({ content: readFileSync('ai-bridge/assets/admin.js', 'utf8') });
  const summary = backups.locator('.aib-diff-details summary');
  assert.equal(previews, 0);
  await summary.click();
  await backups.locator('.aib-diff-add').waitFor();
  assert.equal(previews, 1);
  assert.equal(await backups.locator('.aib-diff-add').textContent(), '+ <img src=placeholder>');
  assert.equal(await backups.locator('.aib-diff img').count(), 0);
  await summary.click();
  await backups.locator('.aib-diff').waitFor({ state: 'detached' });
  console.log('PASS: on-demand backup preview, nonce, text escaping and closing the preview');
} finally { await browser.close(); }
