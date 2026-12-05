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
                    @if ($user->avatar_url)
                        <img src="{{ $user->avatar_url }}" alt="Foto profil {{ $profile->full_name ?: $user->name }}" class="h-full w-full object-cover">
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
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="portal-button" wire:click="updateAvatar" wire:loading.attr="disabled" wire:target="photo,updateAvatar">
                        Simpan foto
                    </button>
                    @if ($user->avatar_url)
                        <button type="button" class="portal-button" wire:click="removeAvatar" wire:confirm="Hapus foto profil saat ini?" wire:loading.attr="disabled" wire:target="removeAvatar">
                            Hapus foto
                        </button>
                    @endif
                </div>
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
                <div><dt class="text-xs portal-muted">Jenis Kelamin</dt><dd class="mt-1 font-semibold">{{ $profile->gender ?: 'Belum tersedia' }}</dd></div>
            </dl>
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
