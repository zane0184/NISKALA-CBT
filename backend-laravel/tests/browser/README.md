# Browser UI E2E — Profil Guru dan Siswa

Tes ini memakai **Playwright Python + Chromium nyata**. Ia mengompilasi dua template Blade profil aktual melalui Laravel `BladeCompiler`, membuat fixture HTML terisolasi, lalu membuka fixture tersebut di Chromium untuk memeriksa tampilan, navigasi profil, field keamanan, error JavaScript, dan overflow pada viewport mobile.

## Jalankan

Dari direktori `backend-laravel`:

```bash
python -m pip install -r tests/browser/requirements.txt
python -m pytest -q tests/browser/test_profile_pages.py
```

Jika Chromium berada di lokasi khusus:

```bash
PLAYWRIGHT_CHROMIUM_EXECUTABLE=/path/to/chromium python -m pytest -q tests/browser/test_profile_pages.py
```

## Pengujian Blade utama (login, dashboard, dan ujian)

```bash
python tests/browser/render_main_fixtures.php
python -m pytest -q tests/browser/test_main_pages.py
```

Tes tambahan mengompilasi Blade aktual untuk login, dashboard Admin, dashboard Guru, daftar ujian Siswa, dan runner ujian; lalu menguji struktur HTML, kontrol, overflow desktop/mobile pada Chromium. PHP dinamis, cabang kondisional, skrip runtime, autentikasi, dan request server tidak dieksekusi. Ini adalah **static markup/browser UI test**, bukan HTTP E2E.

## Batas cakupan

- Ini adalah browser UI E2E untuk **Blade hasil kompilasi aktual**, bukan simulasi screenshot/DOM statis yang ditulis terpisah.
- Tes ini tidak melakukan login Laravel, request Livewire, submit password ke backend, atau query MySQL.
- HTTP E2E dan pengujian perubahan password harus dijalankan pada staging terisolasi dengan runtime PHP 8.3 beserta ekstensi Laravel, MySQL 8/InnoDB disposable, dan akun uji. Jangan arahkan tes mutasi ke database madrasah yang sedang dipakai.
- File fixture di `.artifacts/` dihasilkan saat tes dan bukan source distribusi.
