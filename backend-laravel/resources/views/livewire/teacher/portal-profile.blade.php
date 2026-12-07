<div class="space-y-6">
    <section>
        <p class="text-xs font-bold uppercase tracking-widest portal-muted">Akun dan identitas</p>
        <h1 class="mt-1 text-2xl font-extrabold md:text-3xl">Profil Guru</h1>
        <p class="mt-2 text-sm portal-muted">Informasi profil ditampilkan sesuai data kepegawaian dan akun yang terdaftar pada madrasah.</p>
    </section>

    @if (session()->has('message'))
        <div role="status" class="portal-card p-4 text-sm font-semibold">{{ session('message') }}</div>
    @endif

    <section class="grid gap-5 lg:grid-cols-[1fr_1.2fr]">
        <div class="portal-card p-5">
            <div class="flex items-center gap-4">
                <div class="flex h-20 w-20 shrink-0 items-center justify-center overflow-hidden rounded-2xl text-2xl font-extrabold" style="background:var(--surface-soft);color:var(--accent)">
                    @if (($user->avatar_url ?? null))
                        <img src="{{ ($user->avatar_url ?? null) }}" alt="Foto profil {{ $profile->full_name ?: $user->name }}" class="h-full w-full object-cover">
                    @else
                        {{ strtoupper(substr($profile->full_name ?: $user->name, 0, 1)) }}
                    @endif
                </div>
                <div class="min-w-0">
                    <h2 class="truncate text-lg font-extrabold">{{ $profile->full_name ?: $user->name }}</h2>
                    <p class="mt-1 text-sm portal-muted">{{ $schoolProfile?->name ?? 'Madrasah belum tersedia' }}</p>
                    <span class="mt-2 inline-flex portal-badge">Akun terautentikasi</span>
                </div>
            </div>

            <div class="mt-5 space-y-3">
                <label for="teacher-profile-photo" class="block text-sm font-semibold">Foto profil</label>
                <input id="teacher-profile-photo" type="file" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
                    class="portal-input" x-on:change="window.niskalaCompressAvatar($event, $wire)">
                <p class="text-xs portal-muted">Pilih foto dari galeri atau kamera. Foto akan dikecilkan maksimal 512 × 512 piksel dan dikompresi sebelum diunggah. Format JPG, PNG, atau WebP; ukuran hasil maksimal 2 MB.</p>
                @error('photo') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                @if (($user->avatar_url ?? null))
                    <button type="button" class="portal-button" wire:click="removeAvatar" wire:confirm="Hapus foto profil saat ini?" wire:loading.attr="disabled" wire:target="removeAvatar">
                        Hapus foto
                    </button>
                @endif
            </div>

            <div class="portal-warning mt-5 text-xs">
                Skema tabel akun pada baseline ini belum memiliki kolom status aktif/nonaktif tersendiri. Status di atas menunjukkan sesi akun yang sedang terautentikasi, bukan pengganti status kepegawaian.
            </div>
            <dl class="mt-5 space-y-3 text-sm">
                <div class="flex justify-between gap-4"><dt class="portal-muted">NSM</dt><dd class="text-right font-semibold">{{ $schoolProfile?->nsm ?? "Belum tersedia" }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="portal-muted">NPSN</dt><dd class="text-right font-semibold">{{ $schoolProfile?->npsn ?? "Belum tersedia" }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="portal-muted">Role portal</dt><dd class="font-semibold">GURU</dd></div>
                <div class="flex justify-between gap-4"><dt class="portal-muted">Email akun</dt><dd class="break-all text-right font-semibold">{{ $user->email }}</dd></div>
            </dl>
        </div>

        <div class="portal-card p-5">
            <h2 class="text-lg font-bold">Identitas Kepegawaian</h2>
            <p class="mt-1 text-sm portal-muted">Identitas inti dan relasi penugasan dikelola oleh Admin Madrasah. Nomor identitas ditampilkan utuh dan hanya dapat dibaca oleh pemilik akun.</p>
            <dl class="mt-5 grid gap-4 sm:grid-cols-2">
                <div><dt class="text-xs portal-muted">Nama Guru</dt><dd class="mt-1 font-semibold">{{ $profile->full_name ?: $user->name }}</dd></div>
                <div><dt class="text-xs portal-muted">Employee Identifier</dt><dd class="mt-1 break-all font-semibold">{{ $profile->employee_identifier ?: 'Belum tersedia' }}</dd></div>
                <div><dt class="text-xs portal-muted">NIP</dt><dd class="mt-1 break-all font-semibold">{{ $profile->nip ?: 'Belum tersedia' }}</dd></div>
                <div><dt class="text-xs portal-muted">NIK</dt><dd class="mt-1 break-all font-semibold">{{ $profile->nik ?: 'Belum tersedia' }}</dd></div>
                <div><dt class="text-xs portal-muted">NUPTK</dt><dd class="mt-1 break-all font-semibold">{{ $profile->nuptk ?: 'Belum tersedia' }}</dd></div>
                <div><dt class="text-xs portal-muted">Jenis Kelamin</dt><dd class="mt-1 font-semibold">{{ \\App\\Support\\GenderLabel::fullLabel($profile->gender) ?? 'Belum tersedia' }}</dd></div>
            </dl>
        </div>
    </section>

    <section class="portal-card max-w-2xl p-5" id="teacher-passkey-security">
        <input type="hidden" id="teacher-passkey-csrf" value="{{ method_exists(session(), 'token') ? session()->token() : '' }}">
        <h2 class="text-lg font-bold">Keamanan &amp; Login Cepat (Sidik Jari / Face ID / PIN Laptop)</h2>
        <p class="mt-1 text-sm portal-muted">Passkey adalah pilihan tambahan untuk masuk lebih cepat. Login Username dan Password tetap tersedia seperti biasa.</p>
        <div class="mt-4 space-y-3">
            <label for="teacher-passkey-device-name" class="block text-sm font-semibold">Nama perangkat (opsional)</label>
            <input id="teacher-passkey-device-name" type="text" maxlength="120" class="portal-input" placeholder="Otomatis mengikuti nama browser/perangkat">
            <button type="button" id="teacher-register-passkey" class="portal-button">Daftarkan Perangkat Ini</button>
            <p id="teacher-passkey-message" role="status" aria-live="polite" class="text-sm portal-muted"></p>
        </div>
        <div class="mt-5 border-t pt-4" style="border-color:var(--border)">
            <h3 class="font-bold">Perangkat terdaftar</h3>
            <ul class="mt-3 space-y-3">
                @forelse (($user->passkeys ?? collect()) as $passkey)
                    <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3" style="border-color:var(--border)">
                        <div class="min-w-0">
                            <p class="break-words text-sm font-semibold">{{ $passkey->device_name }}</p>
                            <p class="text-xs portal-muted">Terakhir dipakai: {{ $passkey->last_used_at?->format('d/m/Y H:i') ?? 'Belum pernah' }}</p>
                        </div>
                        <button type="button" class="portal-button" data-passkey-delete="{{ $passkey->id }}">Hapus</button>
                    </li>
                @empty
                    <li class="text-sm portal-muted">Belum ada perangkat Passkey yang terdaftar.</li>
                @endforelse
            </ul>
        </div>
    </section>

    <section class="portal-card max-w-2xl p-5">
        <h2 class="text-lg font-bold">Status Profil</h2>
        <p class="mt-1 text-sm portal-muted">Bagikan status singkat pada profilmu. Maksimal 160 karakter.</p>
        <form wire:submit="saveBioStatus" class="mt-5 space-y-3">
            <label for="teacher-bio-status" class="block text-sm font-semibold">Status singkat</label>
            <textarea id="teacher-bio-status" wire:model.live.debounce.300ms="bioStatus" class="portal-input" rows="3" maxlength="160" placeholder="Tuliskan status singkat..."></textarea>
            @error('bioStatus') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <div class="flex items-center justify-between gap-3">
                <span class="text-xs portal-muted">{{ max(0, 160 - mb_strlen($bioStatus ?? '')) }} karakter tersisa</span>
                <button type="submit" class="portal-button" wire:loading.attr="disabled" wire:target="saveBioStatus">Simpan status</button>
            </div>
        </form>
    </section>

    <section class="portal-card max-w-2xl p-5">
        <h2 class="text-lg font-bold">Informasi Kontak</h2>
        <p class="mt-1 text-sm portal-muted">Pada fondasi ini Guru hanya dapat memperbarui nomor kontak. Email dan identitas kepegawaian tetap read-only sampai tersedia alur verifikasi/perubahan resmi.</p>
        <form wire:submit="savePhone" class="mt-5 space-y-3">
            <label for="teacher-phone" class="block text-sm font-semibold">Nomor Kontak</label>
            <input id="teacher-phone" type="text" wire:model="phone" class="portal-input" maxlength="30" autocomplete="tel" placeholder="Masukkan nomor kontak">
            @error('phone') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            <button type="submit" class="portal-button" wire:loading.attr="disabled">Simpan Nomor Kontak</button>
        </form>
    </section>
</div>

@script
<script>
    (() => {
        const registerButton = document.getElementById('teacher-register-passkey');
        const passkeyRegisterOptionsUrl = @json(app()->bound('url') ? route('passkeys.register.options', [], false) : '/passkeys/register/options');
        const passkeyRegisterUrl = @json(app()->bound('url') ? route('passkeys.register', [], false) : '/passkeys/register');
        if (!registerButton) return;
        const message = document.getElementById('teacher-passkey-message');
        const csrf = document.getElementById('teacher-passkey-csrf')?.value;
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
            message.textContent = 'Browser/perangkat ini belum mendukung Passkey atau koneksi belum aman (HTTPS).';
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
                    device_name: document.getElementById('teacher-passkey-device-name').value.trim() || navigator.userAgent
                });
                message.textContent = 'Perangkat berhasil didaftarkan.';
                window.location.reload();
            } catch (error) {
                message.textContent = error.name === 'NotAllowedError' ? 'Pendaftaran dibatalkan atau tidak diselesaikan.' : (error.message || 'Pendaftaran Passkey gagal.');
                registerButton.disabled = false;
            }
        });
        document.querySelectorAll('[data-passkey-delete]').forEach(button => {
            button.addEventListener('click', async () => {
                if (!window.confirm('Hapus perangkat Passkey ini?')) return;
                button.disabled = true;
                try {
                    await request('/passkeys/' + encodeURIComponent(button.dataset.passkeyDelete), 'DELETE');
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
