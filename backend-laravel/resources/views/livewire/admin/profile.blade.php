<div class="mx-auto max-w-5xl space-y-6">
    <section>
        <p class="text-xs font-bold uppercase tracking-widest text-slate-500">Akun dan keamanan</p>
        <h2 class="mt-1 text-2xl font-extrabold text-navy-900">Profil Admin Madrasah</h2>
        <p class="mt-2 text-sm text-slate-600">Informasi akun administrator dan pengaturan keamanan akses.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-800">{{ session('status') }}</div>
    @endif

    <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-center gap-4">
            <div class="flex h-16 w-16 items-center justify-center rounded-2xl bg-emerald-50 text-2xl font-extrabold text-emerald-800">{{ strtoupper(substr($user->name ?: 'A', 0, 1)) }}</div>
            <div class="min-w-0 flex-1">
                <h3 class="truncate text-xl font-extrabold text-navy-900">{{ $user->name }}</h3>
                <p class="mt-1 text-sm text-slate-500">{{ $schoolProfile?->name ?? 'Madrasah' }}</p>
                <div class="mt-2 flex flex-wrap gap-2"><span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">Admin Madrasah</span><span class="rounded-full bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-800">{{ $user->is_active ? 'Akun aktif' : 'Akun nonaktif' }}</span></div>
            </div>
        </div>
    </section>

    <section class="grid gap-5 lg:grid-cols-2">
        <div class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
            <h3 class="text-lg font-bold text-navy-900">Informasi Akun</h3>
            <dl class="mt-5 space-y-4 text-sm">
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Nama</dt><dd class="text-right font-semibold text-slate-900">{{ $user->name }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Username</dt><dd class="break-all text-right font-semibold text-slate-900">{{ $user->username ?: 'Belum tersedia' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Email</dt><dd class="break-all text-right font-semibold text-slate-900">{{ $user->email ?: 'Belum tersedia' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Madrasah</dt><dd class="text-right font-semibold text-slate-900">{{ $schoolProfile?->name ?? 'Belum tersedia' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Terdaftar sejak</dt><dd class="text-right font-semibold text-slate-900">{{ $user->created_at?->format('d/m/Y') ?? 'Belum tercatat' }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-slate-500">Terakhir masuk</dt><dd class="text-right font-semibold text-slate-900">{{ $user->last_login_at?->format('d/m/Y H:i') ?? 'Belum tercatat' }}</dd></div>
            </dl>
            <p class="mt-5 border-t border-slate-100 pt-4 text-xs text-slate-500">Perubahan data administrasi akun dan identitas madrasah dilakukan melalui pengaturan yang memiliki kewenangan khusus.</p>
        </div>

        <div class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
            <h3 class="text-lg font-bold text-navy-900">Keamanan Akun</h3>
            <p class="mt-1 text-sm text-slate-600">Ganti password Admin. Password saat ini harus diverifikasi sebelum perubahan disimpan.</p>
            <form wire:submit="changePassword" class="mt-5 space-y-4" autocomplete="off">
                <div><label for="admin-current-password" class="mb-1 block text-sm font-semibold">Password Saat Ini</label><input id="admin-current-password" type="password" wire:model="currentPassword" autocomplete="current-password" class="w-full rounded-xl border border-slate-300 px-4 py-3" required>@error('currentPassword')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="admin-new-password" class="mb-1 block text-sm font-semibold">Password Baru</label><input id="admin-new-password" type="password" wire:model="newPassword" minlength="8" autocomplete="new-password" class="w-full rounded-xl border border-slate-300 px-4 py-3" required><p class="mt-1 text-xs text-slate-500">Minimal 8 karakter.</p>@error('newPassword')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="admin-new-password-confirmation" class="mb-1 block text-sm font-semibold">Konfirmasi Password Baru</label><input id="admin-new-password-confirmation" type="password" wire:model="newPassword_confirmation" minlength="8" autocomplete="new-password" class="w-full rounded-xl border border-slate-300 px-4 py-3" required></div>
                <button type="submit" wire:loading.attr="disabled" wire:target="changePassword" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-navy-900 px-5 py-3 font-semibold text-white hover:bg-navy-800">Simpan Password Baru</button>
            </form>
        </div>
    </section>
</div>
