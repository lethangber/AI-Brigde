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
  await page.setContent(html);
  await page.addScriptTag({ content: readFileSync('ai-bridge/assets/connect.js', 'utf8') });
  if (process.env.QA_SCREENSHOT) await page.screenshot({ path: process.env.QA_SCREENSHOT, fullPage: true });
  assert.equal(await page.locator('#aib-tools option').count(), 21);
  assert.match(await page.locator('#aib-snippet').innerText(), /fixture-only/);
  assert.equal(await page.evaluate(() => window.AIB_CONNECT.secret), undefined);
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
  await page.setViewportSize({ width: 375, height: 900 });
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
  console.log('PASS: application selection, universal prompt, credential cleanup, ping success/401, web OAuth, clipboard fallback, mobile width');
} finally { await browser.close(); }
