> **KEPUTUSAN ARSITEKTUR AKTIF (2026-12-02):** Baca `docs/KEPUTUSAN_ARSITEKTUR_OTORITATIF_2026-12-02.md` sebelum mengerjakan apa pun. Satu paket produk dipasang terpisah di setiap madrasah; setiap instalasi memiliki database dan storage sendiri. Tidak ada multi-tenant atau database operasional bersama. Pusat hanya menangani lisensi dan pembayaran. Dokumen lama yang bertentangan adalah arsip historis, bukan instruksi. Ruang lingkup yang ditunda tidak boleh dibahas atau dikerjakan kecuali pengguna membukanya kembali.

# CBT Madrasah 2027

Repository resmi pengembangan CBT Madrasah. Branch main adalah target sumber utama source code. ZIP hanya digunakan sebagai bahan impor dan audit; bukan sumber utama setelah source tersinkron.

## Struktur source yang dituju

- backend-laravel/ — source backend Laravel 13 / PHP 8.3.
- docs/ — audit, checkpoint, keputusan teknis, dan handover.

## Status sinkronisasi source

Pada 29 November 2026, arsip backend terbaru backend-laravel(5).zip telah diaudit dan salinan source bersih telah disiapkan. Namun, folder backend-laravel/ belum ada di branch main karena konektor GitHub yang tersedia pada sesi audit tidak menyediakan transfer direktori lokal secara massal. Jangan menganggap source sudah masuk GitHub sampai folder dan commit benar-benar terlihat di branch main.

Audit dan checkpoint:
- docs/AUDIT_PREVIEW_IMPORT_BACKEND_LARAVEL_2026-11-29.md
- docs/CHECKPOINT_PREVIEW_2026-11-29.md

## Keamanan

Jangan commit .env, backup .env, APP_KEY, DB_PASSWORD, token bootstrap, atau kredensial lain.
Jangan commit log produksi, dump database, file unggahan privat, cache, session, atau file runtime.
Jangan commit vendor/; dependensi dipulihkan dari composer.lock.

Gunakan .env.example sebagai template konfigurasi lokal. Jalankan migration hanya pada database staging/produksi setelah rencana, backup, preflight, dan persetujuan terpisah.

Lihat HANDOVER_AGENT_CBT_2027.md untuk protokol kerja dan kriteria produksi.