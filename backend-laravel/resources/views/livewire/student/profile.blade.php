<div class="student-profile-page">
    <section class="student-section-heading student-profile-heading"><div><span class="student-eyebrow">AKUN PESERTA DIDIK</span><h1>Profil Saya</h1><p>Periksa identitas, data akademik, dan keamanan akunmu.</p></div><span class="student-count-pill">SISWA</span></section>
    @if (session('status'))<div role="status" class="student-alert student-alert-success">{{ session('status') }}</div>@endif

    <section class="student-profile-hero">
        <div class="student-profile-avatar overflow-hidden">
            @if (($user->avatar_url ?? null))
                <img src="{{ ($user->avatar_url ?? null) }}" alt="Foto profil {{ $profile->full_name ?: $user->name }}" width="66" height="66" class="h-full w-full max-w-full max-h-full rounded-full object-cover overflow-hidden">
            @else
                {{ strtoupper(substr($profile->full_name ?: $user->name, 0, 1)) }}
            @endif
        </div>
        <div class="student-profile-hero-copy min-w-0">
            <span class="student-eyebrow">IDENTITAS SISWA</span><h2>{{ $profile->full_name ?: $user->name }}</h2><p>{{ $schoolProfile?->name ?? 'Madrasah' }}</p>
            <div class="student-profile-badges"><span class="student-profile-badge">Siswa</span><span class="student-profile-badge is-active">{{ $user->is_active ? 'Akun aktif' : 'Akun nonaktif' }}</span></div>
            @if (filled($bioStatus ?? null))
                <p class="mt-2 max-w-2xl text-sm font-medium text-white/90" aria-label="Status singkat siswa">{{ $bioStatus }}</p>
            @endif
        </div>
        <div class="student-profile-hero-decoration" aria-hidden="true">✦</div>
    </section>

    <section class="student-info-card mt-5">
        <div class="student-card-heading"><span class="student-card-icon">◎</span><div><h3>Foto Profil</h3><p>Unggah foto dari galeri atau kamera</p></div></div>
        <div class="mt-4 grid gap-3">
            <input id="student-profile-photo" type="file" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" class="portal-input"
                x-on:change="window.niskalaCompressAvatar($event, $wire)">
            <p class="text-xs portal-muted">Foto dikecilkan maksimal 512 × 512 piksel dan dikompresi di perangkat sebelum diunggah. Format JPG, PNG, atau WebP; ukuran hasil maksimal 2 MB.</p>
            @error('photo')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            @if (($user->avatar_url ?? null))
                <div><button type="button" class="inline-flex items-center rounded-lg bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-700 border border-rose-200 hover:bg-rose-100" wire:click="removeAvatar" wire:confirm="Hapus foto profil saat ini?" wire:loading.attr="disabled" wire:target="removeAvatar">Hapus foto profil</button></div>
            @endif
        </div>
    </section>

    <section class="student-info-card mt-5">
        <div class="student-card-heading"><span class="student-card-icon is-violet">⌁</span><div><h3>Status Profil</h3><p>Status singkat maksimal 160 karakter</p></div></div>
        <form wire:submit="saveBioStatus" class="student-password-form mt-4">
            <div>
                <label for="student-bio-status">Status singkat</label>
                <textarea id="student-bio-status" wire:model.live.debounce.300ms="bioStatus" maxlength="160" rows="3" placeholder="Tuliskan status singkat..." class="portal-input"></textarea>
                @error('bioStatus')<small class="is-error">{{ $message }}</small>@enderror
                <small>{{ max(0, 160 - mb_strlen($bioStatus ?? '')) }} karakter tersisa</small>
            </div>
            <button type="submit" wire:loading.attr="disabled" wire:target="saveBioStatus">Simpan status <span aria-hidden="true">→</span></button>
        </form>
    </section>

    <div class="student-profile-grid mt-5">
        <section class="student-info-card"><div class="student-card-heading"><span class="student-card-icon">◎</span><div><h3>Identitas Pribadi</h3><p>Data diri peserta didik</p></div></div>
            <dl class="student-detail-list">
                <div><dt>Nama lengkap</dt><dd>{{ $profile->full_name ?: $user->name }}</dd></div><div><dt>Jenis kelamin</dt><dd>{{ \App\Support\GenderLabel::fullLabel($profile->gender) ?? 'Belum tersedia' }}</dd></div>
                <div><dt>Tempat lahir</dt><dd>{{ $profile->birth_place ?: 'Belum tersedia' }}</dd></div><div><dt>Tanggal lahir</dt><dd>{{ $profile->birth_date ? \Illuminate\Support\Carbon::parse($profile->birth_date)->format('d/m/Y') : 'Belum tersedia' }}</dd></div>
                <div><dt>Orang tua / wali</dt><dd>{{ $profile->parent_name ?: 'Belum tersedia' }}</dd></div><div><dt>Nomor kontak</dt><dd>{{ $profile->phone ?: 'Belum tersedia' }}</dd></div><div class="is-wide"><dt>Alamat</dt><dd>{{ $profile->address ?: 'Belum tersedia' }}</dd></div>
            </dl>
        </section>
        <section class="student-info-card"><div class="student-card-heading"><span class="student-card-icon is-blue">▤</span><div><h3>Data Peserta Didik</h3><p>Nomor induk dan penempatan kelas</p></div></div>
            <dl class="student-detail-list"><div><dt>NIS</dt><dd>{{ $profile->nis ?: 'Belum tersedia' }}</dd></div><div><dt>NISN</dt><dd>{{ $profile->nisn ?: 'Belum tersedia' }}</dd></div></dl>
            <div class="student-subsection-heading"><h4>Kelas / Rombel</h4><span>AKADEMIK</span></div>
            @if ($rombels->isEmpty())<div class="student-inline-notice">Belum ada rombel yang terhubung dengan akun ini. Hubungi Admin Madrasah jika data kelas belum sesuai.</div>
            @else<ul class="student-rombel-list">@foreach ($rombels as $rombel)<li><span>▦</span>{{ $rombel->name }}</li>@endforeach</ul>@endif
            <p class="student-card-note">Identitas dan penempatan akademik diperbarui melalui administrasi madrasah.</p>
        </section>
        <section class="student-info-card"><div class="student-card-heading"><span class="student-card-icon is-violet">⌁</span><div><h3>Informasi Akun</h3><p>Informasi akses akun CBT</p></div></div>
            <dl class="student-detail-list"><div><dt>Username</dt><dd>{{ $user->username ?: 'Belum tersedia' }}</dd></div><div><dt>Email</dt><dd>{{ $user->email ?: 'Belum tersedia' }}</dd></div><div><dt>Madrasah</dt><dd>{{ $schoolProfile?->name ?? 'Belum tersedia' }}</dd></div><div><dt>Terdaftar sejak</dt><dd>{{ $user->created_at?->format('d/m/Y') ?? 'Belum tercatat' }}</dd></div><div><dt>Terakhir masuk</dt><dd>{{ $user->last_login_at?->format('d/m/Y H:i') ?? 'Belum tercatat' }}</dd></div></dl>
        </section>
        <section class="student-info-card mt-5" id="student-passkey-security">
            <input type="hidden" id="student-passkey-csrf" value="{{ method_exists(session(), 'token') ? session()->token() : '' }}">
            <div class="student-card-heading"><span class="student-card-icon is-green">◇</span><div><h3>Login Cepat Perangkat (Sidik Jari / PIN HP)</h3><p>Passkey pilihan tambahan; password tetap bisa digunakan.</p></div></div>
            <div class="mt-4 grid gap-3">
                <label for="student-passkey-device-name" class="text-sm font-semibold">Nama perangkat (opsional)</label>
                <input id="student-passkey-device-name" type="text" maxlength="120" class="portal-input" placeholder="Nama perangkat otomatis">
                <button type="button" id="student-register-passkey" class="student-profile-badge is-active justify-center">Daftarkan Sidik Jari / PIN HP Ini</button>
                <p id="student-passkey-message" role="status" aria-live="polite" class="text-sm portal-muted"></p>
            </div>
            <div class="student-subsection-heading mt-5"><h4>Perangkat terdaftar</h4><span>PASSKEY</span></div>
            <ul class="mt-3 grid gap-3">
                @forelse (($user->passkeys ?? collect()) as $passkey)
                    <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3">
                        <div class="min-w-0"><p class="break-words text-sm font-semibold">{{ $passkey->device_name }}</p><p class="text-xs portal-muted">Terakhir dipakai: {{ $passkey->last_used_at?->format('d/m/Y H:i') ?? 'Belum pernah' }}</p></div>
                        <button type="button" class="student-profile-badge" data-student-passkey-delete="{{ $passkey->id }}">Hapus</button>
                    </li>
                @empty
                    <li class="text-sm portal-muted">Belum ada perangkat Passkey yang terdaftar.</li>
                @endforelse
            </ul>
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
    <section class="student-info-card student-mobile-logout-card mt-5" aria-label="Keluar dari akun">
        <div class="student-card-heading"><span class="student-card-icon is-violet">↗</span><div><h3>Akhiri Sesi</h3><p>Keluar dari Portal Siswa pada perangkat ini.</p></div></div>
        <form method="POST" action="/logout" class="mt-4">
            @if (method_exists(session(), 'token')) @csrf @endif
            <button type="submit" class="student-mobile-logout-button w-full rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 font-semibold text-rose-700 hover:bg-rose-100"><span aria-hidden="true" class="mr-2">⇥</span>Keluar / Logout</button>
        </form>
    </section>
    <style>
        @media (max-width:1023.98px) {
            .student-profile-page .student-password-form button { background:#059669; color:#fff; border:1px solid #047857; box-shadow:0 1px 3px rgba(5,150,105,.16); }
            .student-profile-page .student-mobile-logout-button { background:#fff1f2; color:#be123c; border:1px solid #fecdd3; font-weight:700; }
            .student-profile-page .student-mobile-logout-button:hover { background:#ffe4e6; }
        }
    </style>
    <p class="student-time-note">Jika terdapat data yang tidak sesuai, hubungi Admin Madrasah.</p>
</div>

@script
<script>
    (() => {
        const registerButton = document.getElementById('student-register-passkey');
        const passkeyRegisterOptionsUrl = @json(app()->bound('url') ? route('passkeys.register.options', [], false) : '/passkeys/register/options');
        const passkeyRegisterUrl = @json(app()->bound('url') ? route('passkeys.register', [], false) : '/passkeys/register');
        if (!registerButton) return;
        const message = document.getElementById('student-passkey-message');
        const csrf = document.getElementById('student-passkey-csrf')?.value;
        const toBuffer = value => {
            const binary = atob(value.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - value.length % 4) % 4));
            const bytes = new Uint8Array(binary.length);
            for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
            return bytes.buffer;
        };
        const toBase64Url = buffer => {
            const bytes = new Uint8Array(buffer);
            let binary = '';
            bytes.forEach(byte => binary += String.fromCharCode(byte));
            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
        };
        const request = async (url, method = 'POST', body = undefined) => {
            const response = await fetch(url, {
                method, credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, ...(body ? { 'Content-Type': 'application/json' } : {}) },
                ...(body ? { body: JSON.stringify(body) } : {})
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.message || 'Permintaan Passkey gagal.');
            return data;
        };
        if (!window.isSecureContext || !('PublicKeyCredential' in window) || !navigator.credentials) {
            registerButton.disabled = true;
            message.textContent = 'Perangkat/browser belum mendukung Passkey atau koneksi belum aman (HTTPS).';
            return;
        }
        registerButton.addEventListener('click', async () => {
            registerButton.disabled = true;
            message.textContent = 'Menyiapkan pendaftaran perangkat...';
            try {
                const options = await request(passkeyRegisterOptionsUrl);
                const publicKey = options.publicKey;
                publicKey.challenge = toBuffer(publicKey.challenge);
                publicKey.user.id = toBuffer(publicKey.user.id);
                if (publicKey.excludeCredentials) publicKey.excludeCredentials = publicKey.excludeCredentials.map(item => ({ ...item, id: toBuffer(item.id) }));
                const credential = await navigator.credentials.create({ publicKey });
                if (!credential) throw new Error('Pendaftaran Passkey dibatalkan.');
                const attestation = {
                    id: credential.id, rawId: toBase64Url(credential.rawId), type: credential.type,
                    response: {
                        clientDataJSON: toBase64Url(credential.response.clientDataJSON),
                        attestationObject: toBase64Url(credential.response.attestationObject),
                        transports: credential.response.getTransports ? credential.response.getTransports() : []
                    },
                    clientExtensionResults: credential.getClientExtensionResults()
                };
                await request(passkeyRegisterUrl, 'POST', {
                    credential: attestation,
                    device_name: document.getElementById('student-passkey-device-name').value.trim() || navigator.userAgent
                });
                message.textContent = 'Perangkat berhasil didaftarkan.';
                window.location.reload();
            } catch (error) {
                message.textContent = error.name === 'NotAllowedError' ? 'Pendaftaran dibatalkan atau tidak diselesaikan.' : (error.message || 'Pendaftaran Passkey gagal.');
                registerButton.disabled = false;
            }
        });
        document.querySelectorAll('[data-student-passkey-delete]').forEach(button => {
            button.addEventListener('click', async () => {
                if (!window.confirm('Hapus perangkat Passkey ini?')) return;
                button.disabled = true;
                try {
                    await request('/passkeys/' + encodeURIComponent(button.dataset.studentPasskeyDelete), 'DELETE');
                    window.location.reload();
                } catch (error) {
                    message.textContent = error.message || 'Perangkat gagal dihapus.';
                    button.disabled = false;
                }
            });
        });
    })();

    window.niskalaCompressAvatar = async (event, wire) => {
        const input = event.target;
        const file = input.files && input.files[0];
        if (!file) return;

        try {
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                throw new Error('Pilih file JPG, PNG, atau WebP.');
            }

            const bitmap = await createImageBitmap(file);
            const scale = Math.min(1, 512 / bitmap.width, 512 / bitmap.height);
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const context = canvas.getContext('2d');
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            bitmap.close();

            const toBlob = quality => new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
            let blob = null;
            for (const quality of [0.88, 0.78, 0.68, 0.58, 0.48, 0.38, 0.28]) {
                blob = await toBlob(quality);
                if (blob && blob.size <= 2 * 1024 * 1024) break;
            }

            if (!blob || blob.size > 2 * 1024 * 1024) {
                throw new Error('Foto tidak dapat dikompresi hingga 2 MB. Silakan pilih foto lain.');
            }

            const compressed = new File([blob], 'profile-avatar.jpg', { type: 'image/jpeg', lastModified: Date.now() });
            await new Promise((resolve, reject) => wire.upload('photo', compressed, resolve, reject));
            await wire.call('updateAvatar');
        } catch (error) {
            window.alert(error.message || 'Foto gagal diproses.');
        } finally {
            input.value = '';
        }
    };
</script>
@endscript
