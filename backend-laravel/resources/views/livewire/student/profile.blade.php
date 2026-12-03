<div class="student-profile-page">
    <section class="student-section-heading student-profile-heading"><div><span class="student-eyebrow">AKUN PESERTA DIDIK</span><h1>Profil Saya</h1><p>Periksa identitas, data akademik, dan keamanan akunmu.</p></div><span class="student-count-pill">SISWA</span></section>
    @if (session('status'))<div role="status" class="student-alert student-alert-success">{{ session('status') }}</div>@endif
    <section class="student-profile-hero"><div class="student-profile-avatar">{{ strtoupper(substr($profile->full_name ?: $user->name, 0, 1)) }}</div><div class="student-profile-hero-copy"><span class="student-eyebrow">IDENTITAS SISWA</span><h2>{{ $profile->full_name ?: $user->name }}</h2><p>{{ $schoolProfile?->name ?? 'Madrasah' }}</p><div class="student-profile-badges"><span class="student-profile-badge">Siswa</span><span class="student-profile-badge is-active">{{ $user->is_active ? 'Akun aktif' : 'Akun nonaktif' }}</span></div></div><div class="student-profile-hero-decoration" aria-hidden="true">✦</div></section>
    <div class="student-profile-grid">
        <section class="student-info-card"><div class="student-card-heading"><span class="student-card-icon">◎</span><div><h3>Identitas Pribadi</h3><p>Data diri peserta didik</p></div></div>
            <dl class="student-detail-list">
                <div><dt>Nama lengkap</dt><dd>{{ $profile->full_name ?: $user->name }}</dd></div><div><dt>Jenis kelamin</dt><dd>{{ $profile->gender === 'M' ? 'Laki-laki' : ($profile->gender === 'F' ? 'Perempuan' : 'Belum tersedia') }}</dd></div>
                <div><dt>Tempat lahir</dt><dd>{{ $profile->birth_place ?: 'Belum tersedia' }}</dd></div><div><dt>Tanggal lahir</dt><dd>{{ $profile->birth_date ? \Illuminate\Support\Carbon::parse($profile->birth_date)->format('d/m/Y') : 'Belum tersedia' }}</dd></div>
                <div><dt>Orang tua / wali</dt><dd>{{ $profile->parent_name ?: 'Belum tersedia' }}</dd></div><div><dt>Nomor kontak</dt><dd>{{ $profile->phone ?: 'Belum tersedia' }}</dd></div><div class="is-wide"><dt>Alamat</dt><dd>{{ $profile->address ?: 'Belum tersedia' }}</dd></div>
            </dl>
        </section>
        <section class="student-info-card"><div class="student-card-heading"><span class="student-card-icon is-blue">▤</span><div><h3>Data Peserta Didik</h3><p>Nomor induk dan penempatan kelas</p></div></div>
            <dl class="student-detail-list"><div><dt>NIS</dt><dd>{{ $profile->nis ?: 'Belum tersedia' }}</dd></div><div><dt>NISN</dt><dd>{{ $profile->nisn ? '••••••'.substr($profile->nisn, -4) : 'Belum tersedia' }}</dd></div></dl>
            <div class="student-subsection-heading"><h4>Kelas / Rombel</h4><span>AKADEMIK</span></div>
            @if ($rombels->isEmpty())<div class="student-inline-notice">Belum ada rombel yang terhubung dengan akun ini. Hubungi Admin Madrasah jika data kelas belum sesuai.</div>
            @else<ul class="student-rombel-list">@foreach ($rombels as $rombel)<li><span>▦</span>{{ $rombel->name }}</li>@endforeach</ul>@endif
            <p class="student-card-note">Identitas dan penempatan akademik diperbarui melalui administrasi madrasah.</p>
        </section>
        <section class="student-info-card"><div class="student-card-heading"><span class="student-card-icon is-violet">⌁</span><div><h3>Informasi Akun</h3><p>Informasi akses akun CBT</p></div></div>
            <dl class="student-detail-list"><div><dt>Username</dt><dd>{{ $user->username ?: 'Belum tersedia' }}</dd></div><div><dt>Email</dt><dd>{{ $user->email ?: 'Belum tersedia' }}</dd></div><div><dt>Madrasah</dt><dd>{{ $schoolProfile?->name ?? 'Belum tersedia' }}</dd></div><div><dt>Terdaftar sejak</dt><dd>{{ $user->created_at?->format('d/m/Y') ?? 'Belum tercatat' }}</dd></div><div><dt>Terakhir masuk</dt><dd>{{ $user->last_login_at?->format('d/m/Y H:i') ?? 'Belum tercatat' }}</dd></div></dl>
        </section>
        <section class="student-info-card student-security-card"><div class="student-card-heading"><span class="student-card-icon is-green">◇</span><div><h3>Keamanan Akun</h3><p>Ganti password secara mandiri</p></div></div>
            <p class="student-security-intro">Masukkan password lama untuk memastikan perubahan dilakukan oleh pemilik akun.</p>
            <form wire:submit="changePassword" class="student-password-form" autocomplete="off">
                <div><label for="student-current-password">Password lama</label><input id="student-current-password" type="password" wire:model="currentPassword" autocomplete="current-password" required>@error('currentPassword')<small>{{ $message }}</small>@enderror</div>
                <div><label for="student-new-password">Password baru</label><input id="student-new-password" type="password" wire:model="newPassword" minlength="8" autocomplete="new-password" required><small>Minimal 8 karakter.</small>@error('newPassword')<small class="is-error">{{ $message }}</small>@enderror</div>
                <div><label for="student-new-password-confirmation">Konfirmasi password baru</label><input id="student-new-password-confirmation" type="password" wire:model="newPassword_confirmation" minlength="8" autocomplete="new-password" required></div>
                <button type="submit" wire:loading.attr="disabled" wire:target="changePassword">Simpan password baru <span aria-hidden="true">→</span></button>
            </form>
        </section>
    </div>
    <p class="student-time-note">Jika terdapat data yang tidak sesuai, hubungi Admin Madrasah.</p>
</div>
