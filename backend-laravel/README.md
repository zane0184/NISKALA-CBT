> **ATURAN ARSITEKTUR AKTIF:** Baca [dokumen keputusan otoritatif](../docs/KEPUTUSAN_ARSITEKTUR_OTORITATIF_2026-12-02.md). Backend ini dipasang mandiri per madrasah dengan database dan storage sendiri. Tidak ada multi-tenant/database bersama antar-madrasah. Pusat hanya untuk lisensi dan pembayaran. Referensi tenant pada source adalah legacy mismatch yang perlu audit/refactor aman, bukan target desain. Jangan memperluas pekerjaan di luar backend/web operasional lokal madrasah.

---

# CBT Madrasah — Backend

Source backend Laravel untuk CBT Madrasah. Repository ini menjadi sumber utama source code; arsip ZIP hanya dipakai sebagai input impor/audit dan bukan sumber kerja aktif.

## Lingkungan

- PHP 8.3
- Laravel 13
- MySQL 8+ / InnoDB
- Blade + Livewire 3
- Composer 2

## Persiapan lokal

1. Salin `.env.example` menjadi `.env` dan isi konfigurasi lokal sendiri.
2. Jangan memakai `.env` dari arsip lama atau mengunggah kredensial ke Git.
3. Jalankan `composer install`.
4. Siapkan database pengujian terisolasi sebelum menjalankan migration atau test yang memerlukan database.
5. Jalankan pemeriksaan route dan tes sesuai dokumentasi proyek.

## Keamanan source

File `.env`, log, file upload privat, cache, sesi, compiled views, dan `vendor/` tidak disimpan di Git. Dependensi PHP dipulihkan dari `composer.lock` dengan Composer pada lingkungan yang sesuai.

## Preview Soal Guru

Halaman Preview memakai snapshot ujian immutable. Route halaman dan media mensyaratkan akses Portal Guru. Media yang ditampilkan harus tercatat pada snapshot ujian yang sama dan dikirim dengan header privat/no-store. Kunci jawaban tidak dirender.

Pemeriksaan statis tanpa database:

```bash
php verification/preview-static-regression.php
```

Pemeriksaan tersebut bukan pengganti Feature/HTTP test dengan sesi Guru dan database MySQL 8.

## Batas deployment

Jangan menjalankan migration pada database produksi hanya karena source berhasil di-lint atau tes statis lulus. Lakukan backup, preflight, uji staging, dan persetujuan terpisah terlebih dahulu.
