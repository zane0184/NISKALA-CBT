<div class="mx-auto max-w-5xl space-y-6 p-6 md:p-8">
    <div>
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Informasi Madrasah</p>
        <h1 class="mt-1 text-2xl font-bold text-navy-900">Pengumuman Running Text</h1>
        <p class="mt-2 text-sm text-textSecondary">Kelola informasi yang ditampilkan pada portal Admin, Kepala Madrasah, Guru, dan Siswa.</p>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">{{ session('status') }}</div>
    @endif

    <form method="POST" action="{{ route(($isKamad ? 'kamad' : 'admin').'.announcements.store') }}" class="space-y-4 rounded-xl border border-cardBorder bg-white p-5 shadow-sm">
        @csrf
        <label class="block text-sm font-semibold text-navy-900" for="announcement-message">Teks pengumuman</label>
        <textarea id="announcement-message" name="message" rows="3" maxlength="1000" required class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-100" placeholder="Tuliskan informasi untuk warga madrasah...">{{ old('message') }}</textarea>
        @error('message')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        <label class="block text-sm font-semibold text-navy-900" for="announcement-audience">Target Pengguna</label>
        <select id="announcement-audience" name="target_audience" required class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm">
            <option value="ALL" @selected(old('target_audience', 'ALL') === 'ALL')>Semua Pengguna (Seluruh Guru &amp; Siswa)</option>
            <option value="GURU" @selected(old('target_audience') === 'GURU')>Khusus Seluruh Guru</option>
            <option value="SISWA" @selected(old('target_audience') === 'SISWA')>Khusus Seluruh Siswa</option>
        </select>
        @error('target_audience')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        <label class="inline-flex items-center gap-2 text-sm text-navy-900"><input type="checkbox" name="is_active" value="1" checked class="rounded border-cardBorder text-emerald-700 focus:ring-emerald-600"> Langsung tampilkan pada running text</label>
        <div><button type="submit" class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800">Tambah Pengumuman</button></div>
    </form>

    <section class="overflow-hidden rounded-xl border border-cardBorder bg-white shadow-sm">
        <div class="border-b border-cardBorder px-5 py-4"><h2 class="font-bold text-navy-900">Daftar Pengumuman</h2></div>
        @forelse ($announcements as $announcement)
            <article class="space-y-3 border-b border-cardBorder p-5 last:border-b-0">
                <form method="POST" action="{{ route(($isKamad ? 'kamad' : 'admin').'.announcements.update', $announcement->id) }}" class="space-y-2">
                    @csrf
                    @method('PUT')
                    <label class="block text-xs font-semibold uppercase tracking-wide text-textSecondary" for="announcement-{{ $announcement->id }}">Isi pengumuman</label>
                    <textarea id="announcement-{{ $announcement->id }}" name="message" rows="2" maxlength="1000" required class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm">{{ $announcement->message }}</textarea>
                    <label class="block text-xs font-semibold uppercase tracking-wide text-textSecondary" for="audience-{{ $announcement->id }}">Target Pengguna</label>
                    <select id="audience-{{ $announcement->id }}" name="target_audience" required class="w-full rounded-lg border border-cardBorder px-3 py-2 text-sm">
                        <option value="ALL" @selected($announcement->target_audience === 'ALL')>Semua Pengguna (Seluruh Guru &amp; Siswa)</option>
                        <option value="GURU" @selected($announcement->target_audience === 'GURU')>Khusus Seluruh Guru</option>
                        <option value="SISWA" @selected($announcement->target_audience === 'SISWA')>Khusus Seluruh Siswa</option>
                    </select>
                    <button type="submit" class="rounded-lg border border-cardBorder px-3 py-2 text-xs font-semibold text-navy-900 hover:bg-contentBg">Simpan Perubahan</button>
                </form>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <span class="text-xs font-semibold {{ $announcement->is_active ? 'text-emerald-700' : 'text-textSecondary' }}">{{ $announcement->is_active ? 'Aktif ditampilkan' : 'Nonaktif' }}</span>
                    <span class="rounded-full bg-contentBg px-2.5 py-1 text-xs font-semibold text-textSecondary">{{ ['ALL' => 'Semua (Guru &amp; Siswa)', 'GURU' => 'Khusus Guru', 'SISWA' => 'Khusus Siswa'][$announcement->target_audience] ?? 'Semua (Guru &amp; Siswa)' }}</span>
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route(($isKamad ? 'kamad' : 'admin').'.announcements.toggle', $announcement->id) }}">@csrf<button class="rounded-lg border border-cardBorder px-3 py-2 text-xs font-semibold text-navy-900 hover:bg-contentBg" type="submit">{{ $announcement->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>
                        <form method="POST" action="{{ route(($isKamad ? 'kamad' : 'admin').'.announcements.delete', $announcement->id) }}" onsubmit="return confirm('Hapus pengumuman ini?')">@csrf @method('DELETE')<button class="rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50" type="submit">Hapus</button></form>
                    </div>
                </div>
            </article>
        @empty
            <p class="px-5 py-8 text-center text-sm text-textSecondary">Belum ada pengumuman. Running text menampilkan pesan sambutan bawaan.</p>
        @endforelse
    </section>
</div>
