@extends('installer.layout')

@section('title', 'NISKALA-CBT — Otorisasi Installer')

@section('content')
<style>
    .installer-card h1 { color: #12345b; font-size: 1.65rem; font-weight: 800; letter-spacing: .01em; }
    .installer-card .installer-brand { color: #12345b; font-weight: 900; letter-spacing: .04em; margin-bottom: .35rem; }
    .installer-card form label { display: block; color: #172b4d; font-weight: 700; margin: 1rem 0 .45rem; }
    .installer-card form input#bootstrap_token {
        display: block; width: 100%; min-height: 48px; box-sizing: border-box;
        color: #14213d !important; background: #fff !important;
        border: 2px solid #526581 !important; border-radius: 8px;
        padding: .75rem .9rem; font-size: 1rem; opacity: 1 !important;
    }
    .installer-card form input#bootstrap_token:focus {
        outline: 3px solid rgba(37, 99, 235, .2); border-color: #1d4ed8 !important;
    }
    .installer-card form button[type="submit"] {
        display: inline-flex; align-items: center; justify-content: center;
        min-height: 46px; margin-top: 1rem; padding: .7rem 1.25rem;
        color: #fff !important; background: #174ea6 !important;
        border: 1px solid #123d83 !important; border-radius: 8px;
        font-weight: 800; cursor: pointer; opacity: 1;
    }
    .installer-card form button[type="submit"]:hover { background: #123d83 !important; }
    .installer-card form button[type="submit"]:disabled { color: #fff !important; background: #66758a !important; cursor: not-allowed; }
</style>
<div class="installer-card">
    <div class="installer-brand">NISKALA-CBT</div>
    <h1>Otorisasi Operator</h1>
    <p>Masukkan token bootstrap operator untuk membuka wizard instalasi. Token dibuat otomatis saat aplikasi pertama kali dijalankan.</p>

    @if (!$tokenConfigured)
        <div class="alert alert-danger" role="alert">
            Token bootstrap belum tersedia atau formatnya tidak valid. Periksa permission file .env melalui File Manager hosting, lalu muat ulang halaman ini.
        </div>
    @endif

    @if (session('error'))
        <div class="alert alert-warning" role="alert">{{ session('error') }}</div>
    @endif

    @if ($errors->has('bootstrap_token'))
        <div class="alert alert-danger" role="alert">{{ $errors->first('bootstrap_token') }}</div>
    @endif

    <form method="POST" action="{{ route('installer.authorize') }}" autocomplete="off">
        @csrf
        <label for="bootstrap_token">Token bootstrap operator</label>
        <input id="bootstrap_token" name="bootstrap_token" type="password" required minlength="32" maxlength="512" autocomplete="new-password" spellcheck="false" placeholder="Tempel token bootstrap di sini">
        <button type="submit" @disabled(!$tokenConfigured)>Buka Installer</button>
    </form>
    <p class="text-muted">Token tersimpan di .env sebagai CBT_INSTALLER_BOOTSTRAP_TOKEN. Demi keamanan, token tidak ditampilkan pada endpoint publik ini. Otorisasi sesi berlaku maksimal 60 menit; jangan membagikan token melalui chat atau email.</p>
</div>
@endsection
