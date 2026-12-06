# NISKALA-CBT

Sistem Computer Based Test (CBT) Mandiri untuk Madrasah Ibtidaiyah berbasis Kurikulum Merdeka & KBC (Laravel 13, PHP 8.3, MySQL 8, Livewire v3, Redis).

## Arsitektur & Aturan Kerja
- **Standalone Per Madrasah:** Setiap madrasah memiliki instalasi mandiri dengan database MySQL 8 dan storage sendiri. Sistem `tenant` hanya digunakan untuk lisensi dan pembayaran.
- **Quality Gate:** Setiap perubahan wajib menjaga seluruh suite pengujian (229+ PHPUnit tests, Chromium browser tests, dan HTTP smoke checks) tetap hijau (`PASS`).
- **Kebersihan Repositori:** Dilarang mengunggah file `.env`, `vendor/`, log runtime, maupun membuat file audit/backup manual.
