const { test, expect } = require('@playwright/test');

// These tests exercise the real Laravel HTTP response. They do not authenticate,
// mutate records, or require production credentials.
test.describe('CBT Web — responsive login and guest route security', () => {
  test('login page renders at the target viewport without horizontal overflow', async ({ page }, testInfo) => {
    const response = await page.goto('/login', { waitUntil: 'networkidle' });
    expect(response, 'GET /login must return an HTTP response').not.toBeNull();
    expect(response.status(), 'GET /login must return HTTP 200').toBe(200);

    await expect(page.locator('meta[name="viewport"]')).toHaveAttribute('content', /width=device-width/);
    await expect(page.locator('#loginForm')).toBeVisible();
    await expect(page.locator('#identifier')).toBeVisible();
    await expect(page.locator('#password')).toBeVisible();
    await expect(page.locator('#submitBtn')).toBeVisible();

    const dimensions = await page.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      bodyWidth: document.body.scrollWidth,
      viewportHeight: document.documentElement.clientHeight,
    }));
    expect(dimensions.documentWidth, `Horizontal overflow: ${JSON.stringify(dimensions)}`).toBeLessThanOrEqual(dimensions.viewportWidth + 1);
    expect(dimensions.bodyWidth, `Body overflow: ${JSON.stringify(dimensions)}`).toBeLessThanOrEqual(dimensions.viewportWidth + 1);

    await page.screenshot({
      path: testInfo.outputPath(`login-${testInfo.project.name}.png`),
      fullPage: true,
    });
  });

  test('guest cannot open teacher exam preview', async ({ page }) => {
    const response = await page.request.get('/exams/00000000-0000-4000-8000-000000000001/preview', {
      maxRedirects: 0,
    });
    expect(response.status()).toBe(302);
    expect(response.headers().location || '').toMatch(/\/login(?:\?|$)/);
  });
});
