// @ts-check
const { defineConfig } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

if (process.platform === 'linux' && !process.env.CI) {
  execFileSync('bash', [path.join(__dirname, 'quiet-test.sh'), String(process.pid)]);
}

module.exports = defineConfig({
  testDir: '.',
  timeout: 120_000,
  expect: { timeout: 15_000 },
  reporter: 'list',
  workers: 1,
  use: {
    baseURL: process.env.APP_URL || 'http://localhost:8081',
    headless: true,
  },
  retries: 0,
});
