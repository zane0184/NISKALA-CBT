@extends('installer.layout')

@section('content')
<div class="space-y-6">
    <div>
        <h2 class="text-xl font-extrabold text-navy-900">Langkah 3: Migrasi Skema Database</h2>
        <p class="text-sm text-textSecondary mt-1">Skema dibuat bertahap dalam beberapa request singkat. Database target harus baru dan sudah diverifikasi.</p>
    </div>

    @if (!$canRunMigrations)
        <div class="p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-900 text-sm rounded-r-xl shadow-sm space-y-2">
            <div class="font-bold">Proteksi Database Aktif — Migrasi Diblokir</div>
            <p class="text-xs">{{ $databaseStatus['message'] ?? 'Database belum diverifikasi.' }}</p>
            <p class="text-xs">Installer tidak akan menghapus database yang tidak terikat pada sesi verifikasi ini.</p>
        </div>
        <div class="pt-4 border-t border-cardBorder">
            <a href="{{ route('installer.database') }}" class="inline-flex px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-sm rounded-xl transition shadow-md">Kembali ke Konfigurasi Database</a>
        </div>
    @else
        <div class="p-4 bg-contentBg border border-cardBorder rounded-xl space-y-3">
            <h3 class="text-sm font-bold text-navy-900">Target database terverifikasi</h3>
            <p class="text-xs text-textSecondary">Batch pertama membersihkan hanya database yang sudah diverifikasi. Migration dijalankan per kelompok kecil; data awal diproses per seeder agar koneksi Cloudflare/shared hosting tidak menunggu satu request panjang.</p>
        </div>

        <form id="installer-migration-form" action="{{ route('installer.migrations.run') }}" method="POST" class="pt-4 border-t border-cardBorder space-y-4">
            @csrf
            <div id="migration-progress-panel" class="hidden space-y-2" aria-live="polite">
                <div class="flex items-center justify-between text-xs font-semibold text-navy-900">
                    <span id="migration-progress-status">Menyiapkan database...</span>
                    <span id="migration-progress-percent">0%</span>
                </div>
                <div class="w-full h-3 bg-slate-200 rounded-full overflow-hidden">
                    <div id="migration-progress-bar" class="h-full bg-emerald-600 rounded-full transition-all duration-300" style="width: 0%"></div>
                </div>
                <p id="migration-progress-detail" class="text-xs text-textSecondary">Request akan dijalankan secara berurutan. Jangan tutup halaman.</p>
            </div>
            <div class="flex justify-end">
                <button id="migration-start-button" type="submit" class="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 disabled:cursor-wait text-white font-bold text-sm rounded-xl transition shadow-md flex items-center gap-2">
                    <span>Jalankan Migrasi Database</span>
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                </button>
            </div>
        </form>
    @endif
</div>

@if ($canRunMigrations)
<script>
(() => {
    const form = document.getElementById('installer-migration-form');
    if (!form) return;

    const button = document.getElementById('migration-start-button');
    const panel = document.getElementById('migration-progress-panel');
    const bar = document.getElementById('migration-progress-bar');
    const percent = document.getElementById('migration-progress-percent');
    const status = document.getElementById('migration-progress-status');
    const detail = document.getElementById('migration-progress-detail');
    const csrf = form.querySelector('input[name="_token"]').value;
    const endpoint = @json(route('installer.migrations.batch'));
    const adminUrl = @json(route('installer.admin'));
    let running = false;

    const updateProgress = (value, message, extra = '') => {
        const safeValue = Math.max(0, Math.min(100, Number(value) || 0));
        bar.style.width = safeValue + '%';
        percent.textContent = Math.round(safeValue) + '%';
        status.textContent = message || 'Memproses instalasi...';
        detail.textContent = extra || 'Request berikutnya akan dimulai otomatis.';
    };

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (running) return;

        running = true;
        button.disabled = true;
        panel.classList.remove('hidden');
        updateProgress(0, 'Menyiapkan database...', 'Mengamankan siklus instalasi.');

        let batch = 0;
        while (true) {
            let response = null;
            let payload = null;
            let attempt = 0;

            while (attempt <= 2) {
                try {
                    response = await fetch(endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: JSON.stringify({ batch })
                    });
                    payload = await response.json();
                    if (response.ok) break;
                    if (response.status < 500) {
                        running = false;
                        button.disabled = false;
                        updateProgress(Number(percent.textContent.replace('%', '')), 'Batch migrasi ditolak', payload.message || 'Periksa status installer.');
                        return;
                    }
                    if (attempt === 2) throw new Error(payload.message || 'Server belum dapat memproses batch.');
                } catch (error) {
                    if (attempt === 2) {
                        running = false;
                        button.disabled = false;
                        updateProgress(Number(percent.textContent.replace('%', '')), 'Koneksi terputus', error.message || 'Silakan coba kembali; checkpoint batch aman untuk dilanjutkan.');
                        return;
                    }
                }
                attempt++;
                detail.textContent = 'Koneksi sedang dicoba ulang (' + attempt + '/2)...';
                await new Promise(resolve => setTimeout(resolve, 700 * attempt));
            }

            if (!payload || !payload.success) {
                running = false;
                button.disabled = false;
                updateProgress(Number(percent.textContent.replace('%', '')), 'Migrasi belum selesai', payload?.message || 'Periksa log server sebelum mencoba kembali.');
                return;
            }

            updateProgress(payload.percentage, payload.message, 'Skema: ' + payload.processed_count + '/' + payload.total_count + ' migration.');
            if (payload.completed) {
                updateProgress(100, 'Instalasi database selesai', 'Lima role resmi terverifikasi. Mengalihkan ke Setup Akun Admin Madrasah...');
                window.location.assign(payload.redirect_url || adminUrl);
                return;
            }
            batch = Number(payload.next_batch);
        }
    });
})();
</script>
@endif
@endsection
