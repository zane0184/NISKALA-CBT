# HTTP E2E CBT Madrasah — Playwright (VPS AlmaLinux 8)

Skrip `cbt_full_flow.spec.js` menjalankan alur nyata melalui HTTP: login Admin Madrasah, pemeriksaan cookie sesi, akses dashboard setelah reload, Livewire search pada Pengguna & Akun, edit profil siswa melalui Livewire, verifikasi data setelah reload, pembacaan independen MySQL, lalu logout dan pemeriksaan proteksi route.

> **WAJIB: gunakan staging disposable.** Skrip mengubah nama profil seorang siswa. Jangan arahkan ke database madrasah aktif, database guru/siswa yang sedang dipakai, atau produksi. Gunakan salinan/seed khusus E2E dan backup terpisah. Database wajib bernama dengan penanda `e2e`, `testing`, atau `staging_test`; skrip juga menuntut `CBT_E2E_ALLOW_MUTATIONS=1`.

## 1. Prasyarat

- AlmaLinux 8, PHP 8.3, ekstensi Laravel yang diperlukan termasuk `pdo_mysql`, `mbstring`, `dom`, `xml`, `curl`, `fileinfo`, `openssl`, `tokenizer`, `ctype`, `json`, `bcmath`.
- MySQL 8/InnoDB **khusus staging E2E**, source CBT yang sudah dipasang dan dikonfigurasi.
- Node.js LTS dan npm.
- Akun Admin Madrasah uji dan satu akun Siswa uji dengan NISN unik.
- Web server staging aktif melalui Nginx/PHP-FPM atau server lokal staging; URL harus dapat diakses dari mesin Playwright.

## 2. Siapkan database staging

Buat database baru dengan nama yang jelas, misalnya `cbt_e2e_madrasah`. Atur `.env` aplikasi staging agar menunjuk hanya ke database ini. Jalankan migration dan seeder sesuai prosedur instalasi staging proyek, bukan pada database produksi. Siapkan Admin Madrasah dan siswa uji. Pastikan siswa memiliki `student_profiles.nisn` yang unik.

Jangan jalankan `migrate:fresh` pada database yang berisi data operasional. Jika staging berisi data penting, buat database disposable baru.

## 3. Pasang runner Playwright

Dari root `backend-laravel`:

```bash
npm init -y
npm install --save-dev @playwright/test mysql2
npx playwright install chromium
```

Jika AlmaLinux belum memiliki dependensi Chromium, pasang dependensi browser melalui repositori OS yang disetujui administrator. Skrip ini tidak mengubah konfigurasi Nginx/PHP/MySQL.

## 4. Isi environment E2E

Contoh shell sementara (jangan commit password ke Git):

```bash
export CBT_E2E_BASE_URL='https://staging-e2e.example.test'
export CBT_E2E_ADMIN_IDENTIFIER='admin_e2e'
export CBT_E2E_ADMIN_PASSWORD='GANTI_DENGAN_PASSWORD_UJI'
export CBT_E2E_TARGET_STUDENT_NISN='0123456789'
export CBT_E2E_TARGET_STUDENT_NAME='Siswa Uji CBT'
export CBT_E2E_UPDATED_STUDENT_NAME='Siswa Uji CBT - E2E Persisted'

# Harus sama dengan koneksi DB aplikasi staging
export DB_HOST='127.0.0.1'
export DB_PORT='3306'
export DB_DATABASE='cbt_e2e_madrasah'
export DB_USERNAME='cbt_e2e_user'
export DB_PASSWORD='GANTI_DENGAN_PASSWORD_DB_UJI'
export DB_SSL='0'

# Persetujuan eksplisit untuk mutasi di database disposable saja
export CBT_E2E_ALLOW_MUTATIONS='1'
```

`DB_*` digunakan oleh koneksi verifikasi read-only Playwright; pastikan nilainya menunjuk database yang sama dengan `.env` aplikasi staging. Jangan memakai kredensial database produksi.

## 5. Jalankan

```bash
npx playwright test tests/e2e/cbt_full_flow.spec.js --workers=1 --reporter=line
```

Untuk trace ketika gagal:

```bash
npx playwright test tests/e2e/cbt_full_flow.spec.js --workers=1 --trace=retain-on-failure
```

## 6. Yang diverifikasi

1. Login form berhasil disubmit dan redirect ke `/admin/dashboard`.
2. Cookie sesi tersedia dan dashboard tetap dapat diakses setelah reload.
3. Search Pengguna & Akun mengirim request nyata ke `/livewire/update` dengan respons 2xx.
4. Edit nama profil Siswa memicu request Livewire dan perubahan muncul di DOM.
5. Nama akun (`users.name`) dan nama profil (`student_profiles.full_name`) bertahan setelah reload dan diverifikasi langsung dengan query SELECT MySQL.
6. Logout mengarahkan ke `/login`; akses ulang `/admin/dashboard` juga harus mengarah ke login.

Tes ini **tidak** menjalankan ujian CBT, membuat Attempt, mengirim jawaban, menilai, atau menguji race/fencing multi-device. Itu memerlukan skenario E2E tersendiri dengan exam/participant/seed yang telah disiapkan dan disetujui.

## 7. Catatan keamanan dan pembersihan

- Skrip hanya melakukan `SELECT` pada MySQL untuk verifikasi. Mutasi nama dilakukan melalui alur aplikasi Livewire yang menjalankan service/transaction aplikasi.
- Setelah tes, pulihkan nama siswa uji atau buang database staging disposable seluruhnya.
- Jangan pernah set `CBT_E2E_ALLOW_MUTATIONS=1` pada shell produksi.
- Simpan screenshot/trace sebagai artefak internal dan hapus kredensial environment setelah selesai.
