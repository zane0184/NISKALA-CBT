const { test, expect } = require('@playwright/test');
const mysql = require('mysql2/promise');

const baseURL = process.env.CBT_E2E_BASE_URL;
const identifier = process.env.CBT_E2E_ADMIN_IDENTIFIER;
const password = process.env.CBT_E2E_ADMIN_PASSWORD;
const database = process.env.DB_DATABASE || '';
const targetNisn = process.env.CBT_E2E_TARGET_STUDENT_NISN;
const originalStudentName = process.env.CBT_E2E_TARGET_STUDENT_NAME;
const updatedStudentName = process.env.CBT_E2E_UPDATED_STUDENT_NAME || `E2E-${Date.now()}-${originalStudentName || 'Student'}`;

function assertDisposableDatabase() {
  if (process.env.CBT_E2E_ALLOW_MUTATIONS !== '1') {
    throw new Error('Mutasi ditolak: set CBT_E2E_ALLOW_MUTATIONS=1 hanya setelah memastikan DB adalah database staging disposable.');
  }
  if (!/(^|[_-])(e2e|testing|staging_test)([_-]|$)/i.test(database)) {
    throw new Error(`Mutasi ditolak: DB_DATABASE="${database}" tidak tampak sebagai database khusus E2E. Gunakan nama seperti cbt_e2e_madrasah.`);
  }
  for (const [key, value] of Object.entries({ CBT_E2E_BASE_URL: baseURL, CBT_E2E_ADMIN_IDENTIFIER: identifier, CBT_E2E_ADMIN_PASSWORD: password, CBT_E2E_TARGET_STUDENT_NISN: targetNisn, CBT_E2E_TARGET_STUDENT_NAME: originalStudentName, DB_HOST: process.env.DB_HOST, DB_USERNAME: process.env.DB_USERNAME })) {
    if (!value) throw new Error(`Environment variable wajib belum diisi: ${key}`);
  }
}

async function verifyStudentProfileInDatabase() {
  const connection = await mysql.createConnection({
    host: process.env.DB_HOST,
    port: Number(process.env.DB_PORT || 3306),
    user: process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD || '',
    database,
    charset: 'utf8mb4',
    ssl: process.env.DB_SSL === '1' ? { rejectUnauthorized: true } : undefined,
  });
  try {
    const [rows] = await connection.execute(
      `SELECT u.name AS account_name, sp.full_name AS profile_name, sp.nisn
         FROM student_profiles sp
         INNER JOIN users u ON u.id = sp.user_id AND u.tenant_id = sp.tenant_id
        WHERE sp.nisn = ? AND sp.deleted_at IS NULL
        LIMIT 1`,
      [targetNisn],
    );
    expect(rows).toHaveLength(1);
    expect(rows[0].account_name).toBe(updatedStudentName);
    expect(rows[0].profile_name).toBe(updatedStudentName);
    return rows[0];
  } finally {
    await connection.end();
  }
}

test.describe('CBT Madrasah — HTTP E2E pada database staging disposable', () => {
  test.beforeAll(() => assertDisposableDatabase());

  test('login, session, Livewire update, dan persistensi profil siswa', async ({ page, context }) => {
    const livewireResponses = [];
    page.on('response', response => {
      if (response.url().includes('/livewire/update')) livewireResponses.push({ status: response.status(), url: response.url() });
    });

    await page.goto(`${baseURL}/login`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#loginForm')).toBeVisible();
    await page.locator('#identifier').fill(identifier);
    await page.locator('#password').fill(password);
    await Promise.all([
      page.waitForURL(url => url.pathname === '/admin/dashboard', { timeout: 30000 }),
      page.locator('#submitBtn').click(),
    ]);

    // Session cookie must be present and protected route must remain accessible after reload.
    const cookiesAfterLogin = await context.cookies(baseURL);
    expect(cookiesAfterLogin.some(cookie => cookie.name.includes('session'))).toBeTruthy();
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('heading', { name: 'Dashboard Admin Madrasah' })).toBeVisible();

    // Open user management and trigger a real Livewire search request.
    await page.goto(`${baseURL}/admin/users`, { waitUntil: 'domcontentloaded' });
    const search = page.getByPlaceholder(/Cari nama, identitas/);
    await expect(search).toBeVisible();
    await search.fill(targetNisn);
    await expect.poll(() => livewireResponses.length, { timeout: 15000 }).toBeGreaterThan(0);
    expect(livewireResponses.some(item => item.status >= 200 && item.status < 300)).toBeTruthy();

    // Find the existing student by the configured unique name and open its edit modal.
    const row = page.locator('tr').filter({ hasText: originalStudentName }).first();
    await expect(row).toBeVisible({ timeout: 15000 });
    const editButton = row.getByRole('button', { name: 'Edit profil' });
    await expect(editButton).toBeVisible();
    await editButton.click();
    const nameField = page.locator('[wire\\:model="editName"]');
    await expect(nameField).toBeVisible();
    await nameField.fill(updatedStudentName);
    const beforeSaveCount = livewireResponses.length;
    await page.getByRole('button', { name: 'Simpan Perubahan' }).click();
    await expect.poll(() => livewireResponses.length, { timeout: 20000 }).toBeGreaterThan(beforeSaveCount);
    await expect(page.getByText(updatedStudentName, { exact: true })).toBeVisible({ timeout: 15000 });

    // Verify after full reload (read-after-write), then query MySQL independently.
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.getByText(updatedStudentName, { exact: true })).toBeVisible({ timeout: 15000 });
    const persisted = await verifyStudentProfileInDatabase();
    expect(persisted.nisn).toBe(targetNisn);

    // Logout invalidates the session; protected page must redirect to login.
    await page.locator('form[action="/logout"] button').first().click();
    await expect(page).toHaveURL(/\/login/);
    await page.goto(`${baseURL}/admin/dashboard`, { waitUntil: 'domcontentloaded' });
    await expect(page).toHaveURL(/\/login/);
  });
});
