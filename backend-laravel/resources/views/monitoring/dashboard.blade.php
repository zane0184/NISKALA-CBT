<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Monitoring Ujian Realtime - CBT Madrasah</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        emerald: {
                            50: '#E6F4F1',
                            100: '#D0EAE4',
                            600: '#0F8B72',
                            700: '#0B6B58',
                        },
                        navy: {
                            800: '#1E3452',
                            900: '#14243A',
                        },
                        contentBg: '#F7F9FB',
                        cardBorder: '#E4E9EF',
                        textPrimary: '#172536',
                        textSecondary: '#68778A',
                    }
                }
            }
        }
    </script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style> body { font-family: 'Plus Jakarta Sans', sans-serif; } </style>
</head>
<body class="bg-contentBg text-textPrimary antialiased p-6 md:p-8">
    <div class="max-w-7xl mx-auto space-y-6">
        <!-- Header -->
        <header class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
            <div>
                <a href="{{ url()->previous() }}" class="mb-3 inline-flex items-center gap-2 rounded-lg border border-cardBorder bg-white px-3 py-2 text-sm font-bold text-navy-900 hover:bg-gray-50" aria-label="Kembali ke halaman sebelumnya">← Kembali</a>
                <div class="inline-flex items-center gap-2 px-3 py-1 bg-emerald-50 text-emerald-600 rounded-full text-xs font-bold border border-emerald-100 mb-2">
                    <span class="w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span> Monitoring Realtime
                </div>
                <h1 class="text-2xl font-bold text-navy-900" id="exam-title">Memuat Informasi Ujian...</h1>
                <p class="text-sm text-textSecondary" id="exam-status">Status: -</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex flex-wrap items-center gap-2"><label for="print-room-filter" class="sr-only">Filter ruang Berita Acara</label><select id="print-room-filter" aria-label="Filter ruang Berita Acara" class="rounded-xl border border-cardBorder bg-white px-3 py-3 text-sm font-semibold"><option value="">Semua Ruang</option><option value="__UNASSIGNED__">Belum Diatur Ruang</option></select><a id="print-berita-acara" href="#" target="_blank" rel="noopener" class="inline-flex items-center rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800 hover:bg-emerald-100">Cetak Berita Acara</a></div>
                <div class="bg-navy-900 text-white px-5 py-3 rounded-xl shadow-md text-right">
                    <p class="text-xs font-medium text-gray-300 uppercase tracking-wider">Waktu Server</p>
                    <p class="text-xl font-bold text-emerald-400 font-mono" id="server-time">00:00:00</p>
                </div>
            </div>
        </header>

        <section class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950"><strong>Token ujian dikelola oleh Guru Pembuat Soal/Pengelola Ujian yang memiliki izin.</strong> Pengawas / Guru Pengawas dapat meminta token melalui pengelola ujian; token tidak ditampilkan pada ruang monitoring.</section>

        <!-- Summary Cards Grid -->
        <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4" id="summary-cards">
            <!-- Summary cards injected via JavaScript -->
        </div>

        <!-- Participants Table Card -->
        <div class="bg-white border border-cardBorder rounded-2xl shadow-sm overflow-hidden">
            <div class="p-6 border-b border-cardBorder flex flex-col md:flex-row justify-between items-center gap-4 bg-gray-50/50">
                <h2 class="text-lg font-bold text-navy-900">Daftar Peserta Ujian</h2>
                <div class="flex items-center gap-3">
                    <input id="search-student" type="search" maxlength="100" placeholder="Cari nama siswa…" aria-label="Cari nama siswa" class="w-full md:w-64 border border-cardBorder rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-emerald-600 focus:outline-none">
                    <select id="filter-status" aria-label="Filter status ujian" class="border border-cardBorder rounded-xl px-4 py-2 text-sm font-medium focus:ring-2 focus:ring-emerald-600 focus:outline-none"><option value="">Semua status ujian</option><option value="ATTENTION">Perlu Perhatian</option><option value="RESET">Reset</option><option value="IN_PROGRESS">Sedang Mengerjakan</option><option value="NOT_STARTED">Belum Mulai</option><option value="SUBMITTED">Selesai</option></select>
                    <select id="filter-attendance" aria-label="Filter status kehadiran" class="border border-cardBorder rounded-xl px-4 py-2 text-sm font-medium focus:ring-2 focus:ring-emerald-600 focus:outline-none"><option value="">Semua kehadiran</option><option value="PRESENT">Hadir</option><option value="ABSENT">Tidak Hadir</option><option value="EXCUSED">Izin/Sakit</option><option value="UNMARKED">Belum Ditandai</option></select>
                    <select id="filter-room" aria-label="Filter ruang ujian" class="border border-cardBorder rounded-xl px-4 py-2 text-sm font-medium focus:ring-2 focus:ring-emerald-600 focus:outline-none"><option value="">Semua ruang</option><option value="__UNASSIGNED__">Belum ditentukan</option></select>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3 border-b border-cardBorder bg-white px-6 py-3">
                <label class="flex items-center gap-2 text-xs font-semibold text-textSecondary"><input id="select-all-participants" type="checkbox" class="rounded border-cardBorder"> Pilih semua di halaman</label>
                <select id="assign-room-name" aria-label="Pilih ruang untuk peserta terpilih" class="rounded-lg border border-cardBorder px-3 py-2 text-sm"><option value="Ruang 01">Ruang 01</option><option value="Ruang 02">Ruang 02</option><option value="Ruang 03">Ruang 03</option><option value="Ruang 04">Ruang 04</option><option value="Ruang 05">Ruang 05</option><option value="">Hapus penempatan ruang</option></select>
                <button id="assign-room-button" type="button" class="rounded-lg bg-indigo-700 px-3 py-2 text-xs font-bold text-white hover:bg-indigo-800">Atur Ruang Ujian</button>
                <span id="selected-participant-count" class="text-xs text-textSecondary">0 peserta dipilih</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-cardBorder">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-3 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Pilih</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Nama Siswa</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Ruang Ujian</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Status</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Koneksi</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Sisa Waktu</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Aktivitas Terakhir</th>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-cardBorder" id="participant-table-body">
                        <!-- Table rows injected via JS -->
                    </tbody>
                </table>
            </div>

            <div id="pagination" class="p-4 bg-gray-50 border-t border-cardBorder flex justify-center gap-2">
                <!-- Pagination injected via JS -->
            </div>
        </div>
        <section class="overflow-hidden rounded-2xl border border-cardBorder bg-white shadow-sm"><div class="flex flex-wrap items-center justify-between gap-2 border-b border-cardBorder bg-gray-50/70 p-5"><div><h2 class="font-bold text-navy-900">Log Aktivitas Ruang Ujian</h2><p class="mt-1 text-xs text-textSecondary">Riwayat aktivitas yang aman ditampilkan untuk pemantauan Pengawas / Guru Pengawas.</p></div><span id="event-log-updated" class="text-xs text-textSecondary">Memuat aktivitas…</span></div><ol id="room-event-list" class="max-h-96 space-y-3 overflow-y-auto p-5" aria-live="polite"><li class="text-sm text-textSecondary">Memuat log aktivitas…</li></ol></section>
    </div>

    <div id="summary-error" class="hidden mx-auto mt-4 max-w-7xl rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-800" role="alert" aria-live="polite"></div>
    <div id="participants-error" class="hidden mx-auto mt-4 max-w-7xl rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-800" role="alert" aria-live="polite"></div>
    <div id="control-action-feedback" class="hidden mx-auto mt-4 max-w-7xl rounded-xl border p-4 text-sm font-semibold" role="status" aria-live="polite"></div>
    <div id="makeup-exam-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="makeup-exam-title">
        <form id="makeup-exam-form" class="w-full max-w-xl space-y-4 rounded-2xl border border-cardBorder bg-white p-6 shadow-2xl">
            <div class="flex items-start justify-between gap-4"><div><h2 id="makeup-exam-title" class="text-lg font-bold text-navy-900">Jadwalkan Susulan / Remedial</h2><p id="makeup-exam-student" class="mt-1 text-sm text-textSecondary"></p></div><button id="close-makeup-exam" type="button" class="rounded-lg border border-cardBorder px-3 py-2 text-sm font-bold">Tutup</button></div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1"><label for="makeup-eligible-from" class="text-sm font-bold text-navy-900">Mulai akses (opsional)</label><input id="makeup-eligible-from" name="eligible_from" type="datetime-local" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm"></div>
                <div class="space-y-1"><label for="makeup-eligible-until" class="text-sm font-bold text-navy-900">Batas akhir akses (wajib)</label><input id="makeup-eligible-until" name="eligible_until" type="datetime-local" required class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm"></div>
                <div class="space-y-1 sm:col-span-2"><label for="makeup-attempt-limit" class="text-sm font-bold text-navy-900">Batas attempt khusus (opsional, 1–10)</label><input id="makeup-attempt-limit" name="attempt_limit_override" type="number" min="1" max="10" step="1" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm"></div>
            </div>
            <div class="space-y-1"><label for="makeup-reason" class="text-sm font-bold text-navy-900">Alasan penjadwalan (wajib, 5–255 karakter)</label><textarea id="makeup-reason" name="reason" required minlength="5" maxlength="255" rows="3" class="w-full rounded-xl border border-cardBorder px-4 py-3 text-sm" placeholder="Tuliskan alasan susulan atau remedial"></textarea></div>
            <p id="makeup-exam-feedback" class="hidden rounded-xl border p-3 text-sm font-semibold" role="status" aria-live="polite"></p>
            <div class="flex justify-end gap-2"><button id="cancel-makeup-exam" type="button" class="rounded-xl border border-cardBorder px-4 py-2.5 text-sm font-bold">Batal</button><button id="submit-makeup-exam" type="submit" class="rounded-xl bg-violet-800 px-4 py-2.5 text-sm font-bold text-white">Simpan Jadwal</button></div>
        </form>
    </div>

    <div id="control-action-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="control-action-title">
        <form id="control-action-form" class="w-full max-w-lg space-y-4 rounded-2xl border border-cardBorder bg-white p-6 shadow-2xl">
            <div class="flex items-start justify-between gap-4"><div><h2 id="control-action-title" class="text-lg font-bold text-navy-900">Kendali Attempt</h2><p id="control-action-student" class="mt-1 text-sm text-textSecondary"></p></div><button id="close-control-action" type="button" class="rounded-lg border border-cardBorder px-3 py-2 text-sm font-bold">Tutup</button></div>
            <p id="control-action-warning" class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950"></p>
            <div id="target-device-field" class="space-y-1"><label for="target-device-id" class="text-sm font-bold text-navy-900">ID Perangkat Tujuan</label><input id="target-device-id" name="target_device_id" type="text" maxlength="128" autocomplete="off" class="w-full rounded-xl border border-cardBorder px-4 py-3 text-sm" placeholder="Masukkan ID perangkat tujuan"><p class="text-xs text-textSecondary">Gunakan ID perangkat yang akan mengambil alih ujian, bukan ID lease lama.</p></div>
            <div class="space-y-1"><label for="control-action-reason" class="text-sm font-bold text-navy-900">Alasan Tindakan (10–500 karakter)</label><textarea id="control-action-reason" name="reason" required minlength="10" maxlength="500" rows="4" class="w-full rounded-xl border border-cardBorder px-4 py-3 text-sm" placeholder="Tuliskan alasan tindakan secara jelas"></textarea><p id="control-reason-count" class="text-right text-xs text-textSecondary">0/500 karakter</p></div>
            <label id="force-submit-confirm-wrap" class="hidden flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-900"><input id="force-submit-confirm" type="checkbox" class="mt-1"><span>Saya memahami bahwa tindakan ini akan mengakhiri attempt siswa dan tidak dapat dibatalkan.</span></label>
            <div class="flex justify-end gap-2"><button id="cancel-control-action" type="button" class="rounded-xl border border-cardBorder px-4 py-2.5 text-sm font-bold">Batal</button><button id="submit-control-action" type="submit" class="rounded-xl bg-navy-900 px-4 py-2.5 text-sm font-bold text-white">Konfirmasi Tindakan</button></div>
        </form>
    </div>

    <div id="attempt-detail-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="attempt-detail-title">
        <section class="w-full max-w-xl space-y-4 rounded-2xl border border-cardBorder bg-white p-6 shadow-2xl">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="attempt-detail-title" class="text-lg font-bold text-navy-900">Detail Siswa</h2>
                    <p id="attempt-detail-student" class="mt-1 text-sm text-textSecondary">Memuat data siswa…</p>
                </div>
                <button id="close-attempt-detail" type="button" class="rounded-lg border border-cardBorder px-3 py-2 text-sm font-bold" aria-label="Tutup detail">Tutup</button>
            </div>
            <p id="attempt-detail-message" class="text-sm text-textSecondary" aria-live="polite">Memuat detail Attempt…</p>
            <dl class="grid grid-cols-1 gap-3 rounded-xl bg-contentBg p-4 text-sm sm:grid-cols-2">
                <div><dt class="text-textSecondary">Status</dt><dd id="detail-attempt-status" class="font-bold">-</dd></div>
                <div><dt class="text-textSecondary">Percobaan</dt><dd id="detail-attempt-number" class="font-bold">-</dd></div>
                <div><dt class="text-textSecondary">Mulai</dt><dd id="detail-started-at" class="font-semibold">-</dd></div>
                <div><dt class="text-textSecondary">Batas waktu</dt><dd id="detail-expires-at" class="font-semibold">-</dd></div>
                <div><dt class="text-textSecondary">Dikirim</dt><dd id="detail-submitted-at" class="font-semibold">-</dd></div>
                <div><dt class="text-textSecondary">Waktu server</dt><dd id="detail-server-now" class="font-semibold">-</dd></div>
                <div><dt class="text-textSecondary">Terjawab</dt><dd id="detail-answered-count" class="font-bold">-</dd></div>
                <div><dt class="text-textSecondary">Belum dijawab</dt><dd id="detail-unanswered-count" class="font-bold">-</dd></div>
            </dl>
            <div class="flex justify-end">
                <a id="attempt-result-link" href="#" class="hidden rounded-xl bg-emerald-700 px-4 py-2.5 text-sm font-bold text-white">Buka Detail Hasil</a>
            </div>
        </section>
    </div>

    <div id="login-cards-modal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="login-cards-title">
        <form id="login-cards-form" class="w-full max-w-xl space-y-4 rounded-2xl border border-cardBorder bg-white p-6 shadow-2xl">
            <div class="flex items-start justify-between gap-4"><div><h2 id="login-cards-title" class="text-lg font-bold text-navy-900">Cetak Kartu Login Peserta</h2><p class="mt-1 text-sm text-textSecondary">Pilih cakupan peserta yang akan diterbitkan kartu login-nya.</p></div><button id="close-login-cards" type="button" class="rounded-lg border border-cardBorder px-3 py-2 text-sm font-bold">Tutup</button></div>
            <label class="block space-y-1"><span class="text-sm font-bold text-navy-900">Target penerbitan</span><select id="login-cards-target" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm"><option value="all">Semua Peserta</option><option value="room">Per Ruang</option><option value="selected">Peserta Tercentang</option></select></label>
            <label id="login-cards-room-wrap" class="hidden space-y-1"><span class="text-sm font-bold text-navy-900">Ruang ujian</span><select id="login-cards-room" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm"><option value="">Pilih ruang</option><option value="__UNASSIGNED__">Belum Diatur Ruang</option></select></label>
            <p id="login-cards-selected-count" class="hidden text-sm text-textSecondary"></p>
            <p class="rounded-xl border border-red-300 bg-red-50 p-3 text-sm font-semibold text-red-900">PERINGATAN: Password lama setiap peserta yang masuk dalam target akan direset. Password baru hanya ditampilkan pada kartu cetak ini. Pastikan dokumen dicetak dan dibagikan secara aman.</p>
            <p id="login-cards-feedback" class="hidden rounded-xl border p-3 text-sm font-semibold" role="status" aria-live="polite"></p>
            <div class="flex justify-end gap-2"><button id="cancel-login-cards" type="button" class="rounded-xl border border-cardBorder px-4 py-2.5 text-sm font-bold">Batal</button><button id="submit-login-cards" type="submit" class="rounded-xl bg-navy-900 px-4 py-2.5 text-sm font-bold text-white">Reset Password &amp; Cetak PDF</button></div>
        </form>
    </div>

    <script>
        const examId = "{{ $examId }}";
        const apiBase = "/api/v1/exams/" + encodeURIComponent(examId) + "/monitoring";
        const beritaAcaraLink = document.getElementById('print-berita-acara');
        function updateBeritaAcaraUrl() {
            const room = document.getElementById('print-room-filter').value;
            const params = new URLSearchParams();
            if (room) params.set('room_name', room);
            beritaAcaraLink.href = apiBase + "/berita-acara/pdf" + (params.toString() ? "?" + params.toString() : "");
        }
        updateBeritaAcaraUrl();
        document.getElementById('print-room-filter').addEventListener('change', updateBeritaAcaraUrl);
        let currentPage = 1;
        let searchDebounce = null;

        function showFetchError(panelId, message) {
            const panel = document.getElementById(panelId);
            panel.textContent = message;
            panel.classList.remove('hidden');
        }

        function clearFetchError(panelId) {
            document.getElementById(panelId).classList.add('hidden');
        }

        async function fetchMonitoringJson(url) {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store'
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || result.success !== true) {
                throw new Error(result.message || `Permintaan monitoring gagal (HTTP ${response.status}).`);
            }
            return result;
        }

        async function fetchSummary() {
            try {
                const result = await fetchMonitoringJson(apiBase);
                updateSummaryUI(result.data);
                clearFetchError('summary-error');
            } catch (e) {
                console.error("Summary fetch error", e);
                showFetchError('summary-error', `Ringkasan monitoring tidak dapat dimuat: ${e.message}`);
            }
        }

        async function fetchParticipants(page = 1) {
            currentPage = page;
            try {
                const status = document.getElementById('filter-status').value;
                const attendance = document.getElementById('filter-attendance').value;
                const search = document.getElementById('search-student').value.trim();
                const params = new URLSearchParams({ page: String(page) });
                if (status === 'ATTENTION') params.set('requires_attention', '1');
                else if (status) params.set('status', status);
                if (attendance) params.set('attendance_status', attendance);
                const room = document.getElementById('filter-room').value;
                if (room) params.set('room_name', room);
                if (search) params.set('search', search);
                const url = `${apiBase}/participants?${params.toString()}`;
                const result = await fetchMonitoringJson(url);
                updateParticipantsUI(result.data);
                updateRoomFilter(result.meta.room_names || []);
                updatePaginationUI(result.meta);
                clearFetchError('participants-error');
            } catch (e) {
                console.error("Participants fetch error", e);
                showFetchError('participants-error', `Daftar peserta tidak dapat dimuat: ${e.message}`);
            }
        }


        async function postMonitoringJson(url, payload) {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body: JSON.stringify(payload)
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || result.success !== true) throw new Error(result.message || `Pembaruan monitoring gagal (HTTP ${response.status}).`);
            return result;
        }

        function showControlFeedback(message, isError = false) {
            const panel = document.getElementById('control-action-feedback');
            panel.textContent = message;
            panel.className = 'mx-auto mt-4 max-w-7xl rounded-xl border p-4 text-sm font-semibold ' + (isError ? 'border-red-200 bg-red-50 text-red-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800');
            panel.classList.remove('hidden');
        }

        async function updateParticipantField(select, endpoint, payload, successMessage) {
            const participantId = select.dataset.participantMode || select.dataset.participantAttendance;
            const previousValue = select.dataset.previousValue ?? select.value;
            select.disabled = true;

            try {
                await postMonitoringJson(`${apiBase}/participants/${encodeURIComponent(participantId)}/${endpoint}`, payload);
            } catch (error) {
                select.value = previousValue;
                showControlFeedback(error.message, true);
                select.disabled = false;
                return;
            }

            select.dataset.previousValue = select.value;
            showControlFeedback(successMessage);
            try {
                await Promise.all([fetchParticipants(currentPage), fetchSummary()]);
            } catch (error) {
                showControlFeedback(`${successMessage} Data tersimpan, tetapi penyegaran tampilan gagal: ${error.message}`, false);
            } finally {
                select.disabled = false;
            }
        }

        document.getElementById('participant-table-body').addEventListener('change', event => {
            if (event.target.matches('[data-participant-select]')) {
                updateSelectedParticipantCount();
                return;
            }
            const select = event.target;
            if (select.matches('[data-participant-mode]')) {
                updateParticipantField(select, 'delivery-mode', { delivery_mode_override: select.value || null }, 'Mode pengiriman peserta berhasil diperbarui.');
            } else if (select.matches('[data-participant-attendance]')) {
                updateParticipantField(select, 'attendance', { attendance_status: select.value }, 'Status kehadiran peserta berhasil diperbarui.');
            }
        });

        function updateSummaryUI(data) {
            document.getElementById('exam-title').textContent = data.title;
            document.getElementById('exam-status').textContent = "Status Ujian: " + data.status;
            document.getElementById('server-time').textContent = new Date(data.server_now).toLocaleTimeString();


            const cards = [
                { label: 'Total', value: data.summary.total_participants, border: 'border-navy-900' },
                { label: 'Belum Mulai', value: data.summary.not_started, border: 'border-blue-500' },
                { label: 'Sedang Berjalan', value: data.summary.in_progress, border: 'border-emerald-600' },
                { label: 'Selesai', value: data.summary.submitted, border: 'border-indigo-600' },
                { label: 'Waktu Habis', value: data.summary.expired, border: 'border-red-500' },
                { label: 'Perhatian', value: data.summary.requires_attention, border: 'border-amber-500' }
            ];

            const summaryHtml = cards.map(c => `
                <div class="bg-white p-4 rounded-xl border-l-4 ${c.border} border-y border-r border-cardBorder shadow-sm">
                    <p class="text-xs font-bold text-textSecondary uppercase tracking-wider">${c.label}</p>
                    <p class="text-2xl font-bold text-navy-900 mt-1">${c.value}</p>
                </div>
            `).join('');
            document.getElementById('summary-cards').innerHTML = summaryHtml;
        }

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>\"']/g, character => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '\"': '&quot;',
                "'": '&#39;'
            })[character]);
        }

        function updateParticipantsUI(participants) {
            const tbody = document.getElementById('participant-table-body');
            if (!Array.isArray(participants) || participants.length === 0) {
                tbody.innerHTML = '<tr><td colspan="8" class="px-6 py-10 text-center"><p class="font-bold text-navy-900">Tidak ada peserta yang cocok.</p><p class="mt-1 text-sm text-textSecondary">Belum ada peserta terdaftar, atau filter status, kehadiran, ruang, dan pencarian tidak menemukan hasil. Coba ubah atau hapus filter.</p></td></tr>';
                document.getElementById('select-all-participants').checked = false;
                updateSelectedParticipantCount();
                return;
            }
            tbody.innerHTML = participants.map(p => {
                const attempt = p.attempt;
                const attemptStatus = attempt?.status || 'NOT_STARTED';
                const statusClass = getStatusClass(attemptStatus);
                const lastActivity = attempt?.last_activity_at ? new Date(attempt.last_activity_at).toLocaleTimeString() : '-';
                const syncHealth = attempt?.sync_health || 'UNKNOWN';
                const syncHealthClass = ['OFFLINE', 'SYNC_ERROR', 'UNHEALTHY'].includes(syncHealth)
                    ? 'bg-red-100 text-red-800 border-red-200'
                    : syncHealth === 'SYNC_WARNING' ? 'bg-amber-100 text-amber-900 border-amber-200'
                    : syncHealth === 'HEALTHY' ? 'bg-emerald-100 text-emerald-800 border-emerald-200'
                    : 'bg-slate-100 text-slate-700 border-slate-200';
                const syncHealthLabel = syncHealth === 'HEALTHY' ? 'Baik' : syncHealth === 'SYNC_WARNING' ? 'Perlu cek' : ['OFFLINE', 'SYNC_ERROR', 'UNHEALTHY'].includes(syncHealth) ? 'Terputus' : 'Belum ada data';
                const remaining = attempt && Number.isFinite(Number(attempt.remaining_seconds)) ? formatSeconds(Math.max(0, Number(attempt.remaining_seconds))) : '-';
                const activeAttempt = attempt?.id && ['IN_PROGRESS', 'EXPIRED'].includes(attemptStatus);
                const releaseAction = activeAttempt
                    ? `<button type="button" data-control-action="release-device" data-attempt-id="${escapeHtml(attempt.id)}" data-student-name="${escapeHtml(p.student_name)}" class="rounded-lg border border-amber-300 px-2.5 py-1.5 text-xs font-bold text-amber-900 hover:bg-amber-50">Pindah Perangkat</button>`
                    : '';
                const forceSubmitAction = activeAttempt
                    ? `<button type="button" data-control-action="force-submit" data-attempt-id="${escapeHtml(attempt.id)}" data-student-name="${escapeHtml(p.student_name)}" class="rounded-lg border border-red-300 px-2.5 py-1.5 text-xs font-bold text-red-800 hover:bg-red-50">Paksa Selesai</button>`
                    : '';
                const unlockAction = attempt?.id && attemptStatus === 'LOCKED'
                    ? `<button type="button" data-control-action="unlock-attempt" data-attempt-id="${escapeHtml(attempt.id)}" data-student-name="${escapeHtml(p.student_name)}" class="rounded-lg border border-emerald-400 bg-emerald-50 px-2.5 py-1.5 text-xs font-black text-emerald-900 hover:bg-emerald-100">Buka Kunci</button>`
                    : '';
                const lockedReason = attemptStatus === 'LOCKED' && attempt?.locked_reason
                    ? `<p class="mt-2 max-w-xs whitespace-normal text-xs font-semibold text-red-800">Alasan: ${escapeHtml(attempt.locked_reason)}</p>`
                    : '';
                const detailAction = attempt?.id
                    ? `<button type="button" data-attempt-id="${escapeHtml(attempt.id)}" data-student-name="${escapeHtml(p.student_name)}" class="text-emerald-700 hover:text-emerald-900 underline">Detail Siswa</button>`
                    : '<span class="font-medium text-textSecondary">Belum ada Attempt</span>';
                const roomBadge = p.room_name
                    ? '<span class="inline-flex rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[10px] font-bold text-indigo-800">' + escapeHtml(p.room_name) + '</span>'
                    : '<span class="text-[10px] text-textSecondary">Belum ditentukan</span>';
                const makeupBadge = p.eligible_until
                    ? `<span class="mt-1 inline-flex rounded-full border border-violet-200 bg-violet-50 px-2 py-1 text-[10px] font-bold text-violet-800">Susulan aktif s.d. ${escapeHtml(new Date(p.eligible_until).toLocaleString())}</span>`
                    : '';
                const makeupAction = `<button type="button" data-makeup-exam="1" data-participant-id="${escapeHtml(p.participant_id)}" data-student-name="${escapeHtml(p.student_name)}" data-eligible-from="${escapeHtml(p.eligible_from || '')}" data-eligible-until="${escapeHtml(p.eligible_until || '')}" data-attempt-limit="${escapeHtml(p.attempt_limit_override ?? '')}" class="rounded-lg border border-violet-300 px-2.5 py-1.5 text-xs font-bold text-violet-900 hover:bg-violet-50">Susulan / Remedial</button>`;
                return `
                    <tr class="hover:bg-gray-50/80 transition">
                        <td class="px-3 py-4"><input type="checkbox" data-participant-select="${escapeHtml(p.participant_id)}" aria-label="Pilih ${escapeHtml(p.student_name)}" class="rounded border-cardBorder"></td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-bold text-navy-900">${escapeHtml(p.student_name)}<div class="mt-2 flex flex-col items-start gap-1">${makeupBadge}<span class="text-[10px] font-semibold uppercase tracking-wide text-textSecondary">Mode efektif: ${escapeHtml(p.effective_delivery_mode || 'SEMI_ONLINE')}</span><select data-participant-mode="${escapeHtml(p.participant_id)}" data-previous-value="${escapeHtml(p.delivery_mode_override || '')}" aria-label="Mode pengiriman untuk ${escapeHtml(p.student_name)}" class="max-w-40 rounded-lg border border-cardBorder px-2 py-1 text-xs font-semibold"><option value="" ${!p.delivery_mode_override ? 'selected' : ''}>Ikuti ujian</option><option value="ONLINE" ${p.delivery_mode_override === 'ONLINE' ? 'selected' : ''}>ONLINE</option><option value="SEMI_ONLINE" ${p.delivery_mode_override === 'SEMI_ONLINE' ? 'selected' : ''}>SEMI_ONLINE</option></select></div></td>
                        <td class="px-6 py-4 whitespace-nowrap">${roomBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap"><span class="px-3 py-1 inline-flex text-xs font-bold rounded-full ${statusClass}">${attemptStatus === 'LOCKED' ? 'TERKUNCI (LOCKED)' : escapeHtml(attemptStatus)}</span>${lockedReason}${p.requires_attention ? '<span class="ml-2 text-red-500 font-bold" title="Memerlukan Perhatian">⚠️</span>' : ''}<div class="mt-2"><label class="block text-[10px] font-semibold uppercase tracking-wide text-textSecondary" for="attendance-${escapeHtml(p.participant_id)}">Kehadiran</label><select id="attendance-${escapeHtml(p.participant_id)}" data-participant-attendance="${escapeHtml(p.participant_id)}" data-previous-value="${escapeHtml(p.attendance_status || 'UNMARKED')}" aria-label="Kehadiran ${escapeHtml(p.student_name)}" class="mt-1 rounded-lg border border-cardBorder px-2 py-1 text-xs font-semibold"><option value="UNMARKED" ${(p.attendance_status || 'UNMARKED') === 'UNMARKED' ? 'selected' : ''}>Belum ditandai</option><option value="PRESENT" ${p.attendance_status === 'PRESENT' ? 'selected' : ''}>Hadir</option><option value="ABSENT" ${p.attendance_status === 'ABSENT' ? 'selected' : ''}>Tidak hadir</option><option value="EXCUSED" ${p.attendance_status === 'EXCUSED' ? 'selected' : ''}>Izin</option></select></div></td>
                        <td class="px-6 py-4 whitespace-nowrap"><span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-bold ${syncHealthClass}" title="Status sinkronisasi: ${escapeHtml(syncHealth)}">${syncHealthLabel}</span></td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-mono text-textSecondary">${remaining}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-textSecondary">${lastActivity}</td>
                        <td class="px-6 py-4"><div class="flex min-w-44 flex-col items-start gap-2">${detailAction}${makeupAction}${unlockAction}${releaseAction}${forceSubmitAction}</div></td>
                    </tr>`;
            }).join('');
        }

        function updateRoomFilter(roomNames) {
            const select = document.getElementById('filter-room');
            const selected = select.value;
            const printSelect = document.getElementById('print-room-filter');
            const printSelected = printSelect.value;
            const cardSelect = document.getElementById('login-cards-room');
            const cardSelected = cardSelect.value;
            const options = ['<option value="">Semua ruang</option>', '<option value="__UNASSIGNED__">Belum ditentukan</option>'];
            const printOptions = ['<option value="">Semua Ruang</option>', '<option value="__UNASSIGNED__">Belum Diatur Ruang</option>'];
            const cardOptions = ['<option value="">Pilih ruang</option>', '<option value="__UNASSIGNED__">Belum Diatur Ruang</option>'];
            roomNames.forEach(name => {
                const option = '<option value="' + escapeHtml(name) + '">' + escapeHtml(name) + '</option>';
                options.push(option);
                printOptions.push(option);
                cardOptions.push(option);
            });
            select.innerHTML = options.join('');
            printSelect.innerHTML = printOptions.join('');
            cardSelect.innerHTML = cardOptions.join('');
            if ([...select.options].some(option => option.value === selected)) select.value = selected;
            if ([...printSelect.options].some(option => option.value === printSelected)) printSelect.value = printSelected;
            if ([...cardSelect.options].some(option => option.value === cardSelected)) cardSelect.value = cardSelected;
            updateBeritaAcaraUrl();
        }

        function updateSelectedParticipantCount() {
            const selected = document.querySelectorAll('[data-participant-select]:checked').length;
            document.getElementById('selected-participant-count').textContent = selected + ' peserta dipilih';
        }

        document.getElementById('select-all-participants').addEventListener('change', event => {
            document.querySelectorAll('[data-participant-select]').forEach(input => { input.checked = event.target.checked; });
            updateSelectedParticipantCount();
        });

        document.getElementById('assign-room-button').addEventListener('click', async () => {
            const participantIds = [...document.querySelectorAll('[data-participant-select]:checked')]
                .map(input => input.dataset.participantSelect);
            if (!participantIds.length) {
                showControlFeedback('Pilih minimal satu peserta sebelum mengatur ruang.', true);
                return;
            }

            const button = document.getElementById('assign-room-button');
            button.disabled = true;
            button.textContent = 'Menyimpan…';
            try {
                const result = await postMonitoringJson(apiBase + '/rooms/assign', {
                    participant_ids: participantIds,
                    room_name: document.getElementById('assign-room-name').value || null
                });
                showControlFeedback(result.data.updated_count + ' peserta berhasil diperbarui ke ' + (result.data.room_name || 'tanpa ruang') + '.');
                document.getElementById('select-all-participants').checked = false;
                await fetchParticipants(currentPage);
            } catch (error) {
                showControlFeedback(error.message || 'Penempatan ruang gagal disimpan.', true);
            } finally {
                button.disabled = false;
                button.textContent = 'Atur Ruang Ujian';
            }
        });

        function getStatusClass(status) {
            switch(status) {
                case 'IN_PROGRESS': return 'bg-emerald-50 text-emerald-700 border border-emerald-200';
                case 'SUBMITTED': return 'bg-indigo-50 text-indigo-700 border border-indigo-200';
                case 'EXPIRED': return 'bg-red-50 text-red-700 border border-red-200';
                case 'LOCKED': return 'bg-red-700 text-white border border-red-900';
                default: return 'bg-gray-100 text-gray-700 border border-gray-200';
            }
        }

        function formatSeconds(sec) {
            const h = Math.floor(sec / 3600);
            const m = Math.floor((sec % 3600) / 60);
            const s = sec % 60;
            return [h, m, s].map(v => v.toString().padStart(2, '0')).join(':');
        }

        function updatePaginationUI(meta) {
            const container = document.getElementById('pagination');
            if (meta.last_page <= 1) { container.innerHTML = ''; return; }

            let html = '';
            for (let i = 1; i <= meta.last_page; i++) {
                const activeClass = i === meta.current_page ? 'bg-emerald-600 text-white font-bold' : 'bg-white text-navy-900 border border-cardBorder hover:bg-gray-50';
                html += `<button onclick="fetchParticipants(${i})" class="px-3.5 py-1.5 rounded-lg text-sm transition ${activeClass}">${i}</button>`;
            }
            container.innerHTML = html;
        }

        async function openAttemptDetail(attemptId, studentName) {
            const modal = document.getElementById('attempt-detail-modal');
            const message = document.getElementById('attempt-detail-message');
            const resultLink = document.getElementById('attempt-result-link');
            modal.classList.remove('hidden');
            document.getElementById('attempt-detail-student').textContent = studentName;
            message.textContent = 'Memuat detail Attempt dari server…';
            resultLink.classList.add('hidden');

            ['status', 'number', 'started-at', 'expires-at', 'submitted-at', 'server-now', 'answered-count', 'unanswered-count']
                .forEach(key => {
                    const target = document.getElementById(`detail-${key === 'status' ? 'attempt-status' : key === 'number' ? 'attempt-number' : key}`);
                    if (target) target.textContent = '-';
                });

            try {
                const result = await fetchMonitoringJson(`${apiBase}/attempts/${encodeURIComponent(attemptId)}`);
                const attempt = result.data.attempt;
                const participantName = attempt.participant?.user?.name || studentName;
                const formatDate = value => value ? new Date(value).toLocaleString() : '-';
                document.getElementById('attempt-detail-student').textContent = participantName;
                document.getElementById('detail-attempt-status').textContent = attempt.status || '-';
                document.getElementById('detail-attempt-number').textContent = attempt.attempt_number ?? '-';
                document.getElementById('detail-started-at').textContent = formatDate(attempt.started_at);
                document.getElementById('detail-expires-at').textContent = formatDate(attempt.expires_at);
                document.getElementById('detail-submitted-at').textContent = formatDate(attempt.submitted_at);
                document.getElementById('detail-server-now').textContent = formatDate(result.data.server_now);
                document.getElementById('detail-answered-count').textContent = result.data.stats.answered_count ?? 0;
                document.getElementById('detail-unanswered-count').textContent = result.data.stats.unanswered_count ?? 0;
                message.textContent = 'Detail Attempt berhasil dimuat dari backend.';

                if (['SUBMITTED', 'EXPIRED'].includes(attempt.status)) {
                    resultLink.href = `/guru/exams/${encodeURIComponent(examId)}/results/${encodeURIComponent(attempt.id)}`;
                    resultLink.classList.remove('hidden');
                }
            } catch (error) {
                console.error('Attempt detail fetch error', error);
                message.textContent = `Detail siswa gagal dimuat: ${error.message}`;
            }
        }

        const makeupModal = document.getElementById('makeup-exam-modal');
        const makeupForm = document.getElementById('makeup-exam-form');
        let activeMakeupParticipantId = null;

        function toDateTimeLocal(value) {
            if (!value) return '';
            const date = new Date(value);
            if (Number.isNaN(date.getTime())) return '';
            const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
            return local.toISOString().slice(0, 16);
        }

        function openMakeupExam(participantId, studentName, eligibleFrom, eligibleUntil, attemptLimit) {
            activeMakeupParticipantId = participantId;
            document.getElementById('makeup-exam-student').textContent = studentName;
            document.getElementById('makeup-eligible-from').value = toDateTimeLocal(eligibleFrom);
            document.getElementById('makeup-eligible-until').value = toDateTimeLocal(eligibleUntil);
            document.getElementById('makeup-attempt-limit').value = attemptLimit;
            document.getElementById('makeup-reason').value = '';
            const feedback = document.getElementById('makeup-exam-feedback');
            feedback.textContent = '';
            feedback.classList.add('hidden');
            makeupModal.classList.remove('hidden');
        }

        function closeMakeupExam() {
            makeupModal.classList.add('hidden');
            makeupForm.reset();
            activeMakeupParticipantId = null;
        }

        function showMakeupFeedback(message, isError = false) {
            const feedback = document.getElementById('makeup-exam-feedback');
            feedback.textContent = message;
            feedback.className = 'rounded-xl border p-3 text-sm font-semibold ' +
                (isError ? 'border-red-200 bg-red-50 text-red-800' : 'border-emerald-200 bg-emerald-50 text-emerald-900');
            feedback.classList.remove('hidden');
        }

        makeupForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (!activeMakeupParticipantId) return;

            const eligibleFrom = document.getElementById('makeup-eligible-from').value;
            const eligibleUntil = document.getElementById('makeup-eligible-until').value;
            const attemptLimitRaw = document.getElementById('makeup-attempt-limit').value;
            const reason = document.getElementById('makeup-reason').value.trim();
            if (!eligibleUntil || reason.length < 5 || reason.length > 255
                || (attemptLimitRaw && (!Number.isInteger(Number(attemptLimitRaw)) || Number(attemptLimitRaw) < 1 || Number(attemptLimitRaw) > 10))) {
                showMakeupFeedback('Periksa batas akhir, batas attempt (1–10), dan alasan penjadwalan.', true);
                return;
            }

            const submitButton = document.getElementById('submit-makeup-exam');
            submitButton.disabled = true;
            submitButton.textContent = 'Menyimpan…';
            const payload = {
                eligible_from: eligibleFrom || null,
                eligible_until: eligibleUntil,
                attempt_limit_override: attemptLimitRaw ? Number(attemptLimitRaw) : null,
                reason
            };

            try {
                const response = await fetch(apiBase + '/participants/' + encodeURIComponent(activeMakeupParticipantId) + '/makeup-exam', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                    },
                    body: JSON.stringify(payload)
                });
                const result = await response.json().catch(() => ({}));
                if (!response.ok || result.success !== true) {
                    const validationMessage = result.errors ? Object.values(result.errors).flat().join(' ') : '';
                    throw new Error(validationMessage || result.message || 'Jadwal susulan gagal disimpan (HTTP ' + response.status + ').');
                }

                closeMakeupExam();
                showControlFeedback('Jadwal susulan/remedial berhasil disimpan.', false);
                // fetchParticipants/fetchSummary surface refresh failures in the monitoring error panel.
                await Promise.all([fetchParticipants(currentPage), fetchSummary()]);
            } catch (error) {
                showMakeupFeedback(error.message || 'Jadwal susulan gagal disimpan.', true);
            } finally {
                submitButton.disabled = false;
                submitButton.textContent = 'Simpan Jadwal';
            }
        });

        document.getElementById('close-makeup-exam').addEventListener('click', closeMakeupExam);
        document.getElementById('cancel-makeup-exam').addEventListener('click', closeMakeupExam);
        makeupModal.addEventListener('click', event => {
            if (event.target === makeupModal) closeMakeupExam();
        });

        const controlModal = document.getElementById('control-action-modal');
        const controlForm = document.getElementById('control-action-form');
        let activeControlAction = null;

        function openControlAction(action, attemptId, studentName) {
            activeControlAction = { action, attemptId };
            const release = action === 'release-device';
            const unlock = action === 'unlock-attempt';
            document.getElementById('control-action-title').textContent = unlock ? 'Buka Kunci Attempt Siswa' : release ? 'Pindah Perangkat Siswa' : 'Paksa Selesai Attempt';
            document.getElementById('control-action-student').textContent = studentName + ' · Attempt ' + attemptId;
            document.getElementById('control-action-warning').textContent = unlock
                ? 'Attempt akan kembali ke status IN_PROGRESS. Pastikan siswa siap melanjutkan ujian.'
                : release
                    ? 'Lease perangkat lama akan dicabut. Pastikan ID perangkat tujuan benar agar siswa dapat melakukan claim.'
                    : 'PERINGATAN: Attempt siswa akan diakhiri dan status peserta diselesaikan. Tindakan ini tidak dapat dibatalkan.';
            document.getElementById('target-device-field').classList.toggle('hidden', !release);
            document.getElementById('target-device-id').required = release;
            document.getElementById('force-submit-confirm-wrap').classList.toggle('hidden', release || unlock);
            document.getElementById('force-submit-confirm').required = !release && !unlock;
            document.getElementById('force-submit-confirm').checked = false;
            document.getElementById('target-device-id').value = '';
            document.getElementById('control-action-reason').value = '';
            document.getElementById('control-reason-count').textContent = '0/500 karakter';
            controlModal.classList.remove('hidden');
        }

        function closeControlAction() {
            controlModal.classList.add('hidden');
            controlForm.reset();
            activeControlAction = null;
        }

        function showControlFeedback(message, success) {
            const panel = document.getElementById('control-action-feedback');
            panel.textContent = message;
            panel.className = 'mx-auto mt-4 max-w-7xl rounded-xl border p-4 text-sm font-semibold ' +
                (success ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-red-200 bg-red-50 text-red-800');
            panel.classList.remove('hidden');
        }

        document.getElementById('participant-table-body').addEventListener('click', event => {
            const makeupButton = event.target.closest('[data-makeup-exam]');
            if (makeupButton) {
                openMakeupExam(
                    makeupButton.dataset.participantId,
                    makeupButton.dataset.studentName || 'Siswa',
                    makeupButton.dataset.eligibleFrom || '',
                    makeupButton.dataset.eligibleUntil || '',
                    makeupButton.dataset.attemptLimit || ''
                );
                return;
            }
            const controlButton = event.target.closest('[data-control-action]');
            if (controlButton) {
                openControlAction(controlButton.dataset.controlAction, controlButton.dataset.attemptId, controlButton.dataset.studentName || 'Siswa');
                return;
            }
            const button = event.target.closest('[data-attempt-id]');
            if (button) openAttemptDetail(button.dataset.attemptId, button.dataset.studentName || 'Siswa');
        });

        document.getElementById('control-action-reason').addEventListener('input', event => {
            document.getElementById('control-reason-count').textContent = event.target.value.length + '/500 karakter';
        });

        controlForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (!activeControlAction) return;
            const reason = document.getElementById('control-action-reason').value.trim();
            const targetDeviceId = document.getElementById('target-device-id').value.trim();
            const release = activeControlAction.action === 'release-device';
            if (reason.length < 10 || reason.length > 500 || (release && (!targetDeviceId || targetDeviceId.length > 128))) {
                showControlFeedback('Periksa kembali ID perangkat dan alasan tindakan (10–500 karakter).', false);
                return;
            }
            const unlock = activeControlAction.action === 'unlock-attempt';
            if (!release && !unlock && !document.getElementById('force-submit-confirm').checked) {
                showControlFeedback('Centang konfirmasi sebelum memaksa attempt selesai.', false);
                return;
            }
            const submitButton = document.getElementById('submit-control-action');
            submitButton.disabled = true;
            submitButton.textContent = 'Memproses…';
            const actionPath = unlock ? 'unlock' : activeControlAction.action;
            const endpoint = apiBase + '/attempts/' + encodeURIComponent(activeControlAction.attemptId) + '/' + actionPath;
            const payload = release ? { target_device_id: targetDeviceId, reason } : { reason };
            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                    },
                    body: JSON.stringify(payload)
                });
                const result = await response.json().catch(() => ({}));
                if (!response.ok || result.success !== true) {
                    const validationMessage = result.errors ? Object.values(result.errors).flat().join(' ') : '';
                    throw new Error(validationMessage || result.message || 'Aksi gagal diproses (HTTP ' + response.status + ').');
                }
                closeControlAction();
                showControlFeedback(result.data?.message || (unlock ? 'Attempt berhasil dibuka kembali.' : release ? 'Perangkat berhasil dilepas.' : 'Attempt berhasil dipaksa selesai.'), true);
                await Promise.all([fetchSummary(), fetchParticipants(currentPage), fetchRoomEvents()]);
            } catch (error) {
                showControlFeedback(error.message || 'Aksi gagal diproses.', false);
            } finally {
                submitButton.disabled = false;
                submitButton.textContent = 'Konfirmasi Tindakan';
            }
        });

        document.getElementById('close-control-action').addEventListener('click', closeControlAction);
        document.getElementById('cancel-control-action').addEventListener('click', closeControlAction);
        controlModal.addEventListener('click', event => {
            if (event.target === controlModal) closeControlAction();
        });
        const loginCardsModal = document.getElementById('login-cards-modal');
        const loginCardsForm = document.getElementById('login-cards-form');
        const loginCardsTarget = document.getElementById('login-cards-target');
        const loginCardsRoomWrap = document.getElementById('login-cards-room-wrap');
        const loginCardsSelectedCount = document.getElementById('login-cards-selected-count');
        const loginCardsFeedback = document.getElementById('login-cards-feedback');
        function selectedParticipantIds() {
            return [...document.querySelectorAll('[data-participant-select]:checked')].map(input => input.dataset.participantSelect);
        }
        function refreshLoginCardsTarget() {
            const target = loginCardsTarget.value;
            loginCardsRoomWrap.classList.toggle('hidden', target !== 'room');
            loginCardsSelectedCount.classList.toggle('hidden', target !== 'selected');
            loginCardsSelectedCount.textContent = selectedParticipantIds().length + ' peserta tercentang pada halaman aktif.';
        }
        function closeLoginCardsModal() {
            loginCardsModal.classList.add('hidden');
            loginCardsForm.reset();
            loginCardsFeedback.classList.add('hidden');
            refreshLoginCardsTarget();
        }
        document.getElementById('open-login-cards')?.addEventListener('click', () => {
            refreshLoginCardsTarget();
            loginCardsModal.classList.remove('hidden');
        });
        loginCardsTarget.addEventListener('change', refreshLoginCardsTarget);
        document.getElementById('close-login-cards').addEventListener('click', closeLoginCardsModal);
        document.getElementById('cancel-login-cards').addEventListener('click', closeLoginCardsModal);
        loginCardsModal.addEventListener('click', event => { if (event.target === loginCardsModal) closeLoginCardsModal(); });
        loginCardsForm.addEventListener('submit', async event => {
            event.preventDefault();
            const target = loginCardsTarget.value;
            const payload = {};
            if (target === 'room') {
                const roomName = document.getElementById('login-cards-room').value;
                if (!roomName) {
                    loginCardsFeedback.textContent = 'Pilih ruang ujian terlebih dahulu.';
                    loginCardsFeedback.className = 'rounded-xl border border-red-200 bg-red-50 p-3 text-sm font-semibold text-red-800';
                    loginCardsFeedback.classList.remove('hidden');
                    return;
                }
                payload.room_name = roomName;
            } else if (target === 'selected') {
                payload.participant_ids = selectedParticipantIds();
                if (!payload.participant_ids.length) {
                    loginCardsFeedback.textContent = 'Centang minimal satu peserta pada halaman aktif.';
                    loginCardsFeedback.className = 'rounded-xl border border-red-200 bg-red-50 p-3 text-sm font-semibold text-red-800';
                    loginCardsFeedback.classList.remove('hidden');
                    return;
                }
            }
            const button = document.getElementById('submit-login-cards');
            const preview = window.open('', '_blank');
            button.disabled = true;
            button.textContent = 'Memproses…';
            loginCardsFeedback.classList.add('hidden');
            try {
                const response = await fetch(apiBase + '/login-cards/pdf', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Accept': 'application/json, application/pdf', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                    body: JSON.stringify(payload)
                });
                if (!response.ok) {
                    const result = await response.json().catch(() => ({}));
                    const validationMessage = result.errors ? Object.values(result.errors).flat().join(' ') : '';
                    throw new Error(validationMessage || result.message || 'Penerbitan kartu login gagal (HTTP ' + response.status + ').');
                }
                const blob = await response.blob();
                if (!blob.type.includes('pdf')) throw new Error('Server tidak mengembalikan dokumen PDF.');
                const pdfUrl = URL.createObjectURL(blob);
                if (preview) preview.location.href = pdfUrl;
                else {
                    const link = document.createElement('a');
                    link.href = pdfUrl;
                    link.download = 'kartu-login-peserta.pdf';
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                }
                closeLoginCardsModal();
                showControlFeedback('Kartu login berhasil diterbitkan. Password peserta pada target telah direset; bagikan kartu secara aman.', false);
                window.setTimeout(() => URL.revokeObjectURL(pdfUrl), 60000);
            } catch (error) {
                if (preview) preview.close();
                loginCardsFeedback.textContent = error.message || 'Penerbitan kartu login gagal.';
                loginCardsFeedback.className = 'rounded-xl border border-red-200 bg-red-50 p-3 text-sm font-semibold text-red-800';
                loginCardsFeedback.classList.remove('hidden');
            } finally {
                button.disabled = false;
                button.textContent = 'Reset Password & Cetak PDF';
            }
        });

        document.getElementById('close-attempt-detail').addEventListener('click', () => {
            document.getElementById('attempt-detail-modal').classList.add('hidden');
        });
        document.getElementById('attempt-detail-modal').addEventListener('click', event => {
            if (event.target.id === 'attempt-detail-modal') event.currentTarget.classList.add('hidden');
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') { document.getElementById('attempt-detail-modal').classList.add('hidden'); closeControlAction(); closeMakeupExam(); closeLoginCardsModal(); }
        });
        document.getElementById('filter-status').onchange = () => fetchParticipants(1);
        document.getElementById('filter-attendance').onchange = () => fetchParticipants(1);
        document.getElementById('filter-room').onchange = () => fetchParticipants(1);
        document.getElementById('search-student').addEventListener('input', () => {
            window.clearTimeout(searchDebounce);
            searchDebounce = window.setTimeout(() => fetchParticipants(1), 300);
        });
        async function fetchRoomEvents() {
            try {
                const result = await fetchMonitoringJson(`${apiBase}/events`);
                const events = Array.isArray(result.data?.data) ? result.data.data : [];
                const list = document.getElementById('room-event-list');
                list.innerHTML = events.length ? events.map(event => {
                    const actor = event.actor_name_snapshot || event.user?.name || 'Sistem';
                    const role = event.actor_role_snapshot || event.actor_type || 'Aktivitas';
                    const when = event.created_at ? new Date(event.created_at).toLocaleString() : '-';
                    return `<li class="flex gap-3 border-b border-cardBorder pb-3 last:border-0"><span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-full bg-emerald-600"></span><div class="min-w-0 flex-1"><p class="text-sm font-bold text-navy-900">${escapeHtml(event.action || 'Aktivitas ruang')}</p><p class="mt-0.5 text-xs text-textSecondary">${escapeHtml(actor)} · ${escapeHtml(role)}</p></div><time class="shrink-0 text-right text-xs text-textSecondary">${escapeHtml(when)}</time></li>`;
                }).join('') : '<li class="text-sm text-textSecondary">Belum ada aktivitas yang tercatat.</li>';
                document.getElementById('event-log-updated').textContent = 'Diperbarui ' + new Date().toLocaleTimeString();
            } catch (error) {
                document.getElementById('room-event-list').innerHTML = '<li class="text-sm text-red-700">Log aktivitas tidak dapat dimuat. Periksa koneksi atau akses monitoring.</li>';
                document.getElementById('event-log-updated').textContent = 'Gagal memuat';
            }
        }

        fetchSummary();
        fetchParticipants();
        fetchRoomEvents();
        setInterval(fetchSummary, 5000);
        setInterval(() => fetchParticipants(currentPage), 10000);
        setInterval(fetchRoomEvents, 15000);
    </script>
</body>
</html>
