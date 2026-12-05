<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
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
                <div class="inline-flex items-center gap-2 px-3 py-1 bg-emerald-50 text-emerald-600 rounded-full text-xs font-bold border border-emerald-100 mb-2">
                    <span class="w-2 h-2 rounded-full bg-emerald-600 animate-pulse"></span> Monitoring Realtime
                </div>
                <h1 class="text-2xl font-bold text-navy-900" id="exam-title">Memuat Informasi Ujian...</h1>
                <p class="text-sm text-textSecondary" id="exam-status">Status: -</p>
            </div>
            <div class="bg-navy-900 text-white px-5 py-3 rounded-xl shadow-md text-right">
                <p class="text-xs font-medium text-gray-300 uppercase tracking-wider">Waktu Server</p>
                <p class="text-xl font-bold text-emerald-400 font-mono" id="server-time">00:00:00</p>
            </div>
        </header>

        <section id="exam-token-panel" class="hidden rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm"><div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"><div><p class="text-xs font-extrabold uppercase tracking-wider text-amber-900">Kode Token Ujian</p><p id="exam-token-value" class="mt-1 font-mono text-2xl font-extrabold tracking-widest text-navy-900">—</p><p class="mt-1 text-xs text-amber-900">Bagikan hanya kepada peserta ruang ujian sesuai prosedur madrasah.</p></div><button id="copy-exam-token" type="button" class="rounded-xl bg-amber-800 px-4 py-2.5 text-sm font-bold text-white hover:bg-amber-900">Salin Token</button></div></section>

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
                    <select id="filter-status" aria-label="Filter status peserta" class="border border-cardBorder rounded-xl px-4 py-2 text-sm font-medium focus:ring-2 focus:ring-emerald-600 focus:outline-none"><option value="">Semua</option><option value="ATTENTION">Perlu Perhatian</option><option value="IN_PROGRESS">Sedang Mengerjakan</option><option value="NOT_STARTED">Belum Mulai</option><option value="SUBMITTED">Selesai</option></select>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-cardBorder">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-6 py-3.5 text-left text-xs font-bold text-textSecondary uppercase tracking-wider">Nama Siswa</th>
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
        <section class="overflow-hidden rounded-2xl border border-cardBorder bg-white shadow-sm"><div class="flex flex-wrap items-center justify-between gap-2 border-b border-cardBorder bg-gray-50/70 p-5"><div><h2 class="font-bold text-navy-900">Log Aktivitas Ruang Ujian</h2><p class="mt-1 text-xs text-textSecondary">Riwayat aktivitas yang aman ditampilkan untuk pemantauan proktor.</p></div><span id="event-log-updated" class="text-xs text-textSecondary">Memuat aktivitas…</span></div><ol id="room-event-list" class="max-h-96 space-y-3 overflow-y-auto p-5" aria-live="polite"><li class="text-sm text-textSecondary">Memuat log aktivitas…</li></ol></section>
    </div>

    <div id="monitoring-error" class="hidden mx-auto mt-4 max-w-7xl rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-800" role="alert" aria-live="polite"></div>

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

    <script>
        const examId = "{{ $examId }}";
        const apiBase = "/api/v1/exams/" + encodeURIComponent(examId) + "/monitoring";
        let currentPage = 1;
        let searchDebounce = null;
        let latestExamToken = '';

        function showMonitoringError(message) {
            const panel = document.getElementById('monitoring-error');
            panel.textContent = message;
            panel.classList.remove('hidden');
        }

        function clearMonitoringError() {
            document.getElementById('monitoring-error').classList.add('hidden');
        }

        async function fetchMonitoringJson(url) {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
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
                clearMonitoringError();
            } catch (e) {
                console.error("Summary fetch error", e);
                showMonitoringError(`Ringkasan monitoring tidak dapat dimuat: ${e.message}`);
            }
        }

        async function fetchParticipants(page = 1) {
            currentPage = page;
            try {
                const status = document.getElementById('filter-status').value;
                const search = document.getElementById('search-student').value.trim();
                const params = new URLSearchParams({ page: String(page) });
                if (status === 'ATTENTION') params.set('requires_attention', '1');
                else if (status) params.set('status', status);
                if (search) params.set('search', search);
                const url = `${apiBase}/participants?${params.toString()}`;
                const result = await fetchMonitoringJson(url);
                updateParticipantsUI(result.data);
                updatePaginationUI(result.meta);
                clearMonitoringError();
            } catch (e) {
                console.error("Participants fetch error", e);
                showMonitoringError(`Daftar peserta tidak dapat dimuat: ${e.message}`);
            }
        }

        function updateSummaryUI(data) {
            document.getElementById('exam-title').textContent = data.title;
            document.getElementById('exam-status').textContent = "Status Ujian: " + data.status;
            document.getElementById('server-time').textContent = new Date(data.server_now).toLocaleTimeString();

            latestExamToken = data.token || data.exam_token || '';
            document.getElementById('exam-token-panel').classList.toggle('hidden', !latestExamToken);
            if (latestExamToken) document.getElementById('exam-token-value').textContent = latestExamToken;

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
                const remaining = attempt && Number.isFinite(Number(attempt.remaining_seconds))
                    ? formatSeconds(Math.max(0, Number(attempt.remaining_seconds)))
                    : '-';
                const detailAction = attempt?.id
                    ? `<button type="button" data-attempt-id="${escapeHtml(attempt.id)}" data-student-name="${escapeHtml(p.student_name)}" class="text-emerald-700 hover:text-emerald-900 underline">Detail Siswa</button>`
                    : '<span class="font-medium text-textSecondary">Belum ada Attempt</span>';

                return `
                    <tr class="hover:bg-gray-50/80 transition">
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-bold text-navy-900">${escapeHtml(p.student_name)}</td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            <span class="px-3 py-1 inline-flex text-xs font-bold rounded-full ${statusClass}">
                                ${escapeHtml(attemptStatus)}
                            </span>
                            ${p.requires_attention ? '<span class="ml-2 text-red-500 font-bold" title="Memerlukan Perhatian">⚠️</span>' : ''}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap"><span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-bold ${syncHealthClass}" title="Status sinkronisasi: ${escapeHtml(syncHealth)}">${syncHealthLabel}</span></td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-mono text-textSecondary">${remaining}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-textSecondary">${lastActivity}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-bold">${detailAction}</td>
                    </tr>
                `;
            }).join('');
        }

        function getStatusClass(status) {
            switch(status) {
                case 'IN_PROGRESS': return 'bg-emerald-50 text-emerald-700 border border-emerald-200';
                case 'SUBMITTED': return 'bg-indigo-50 text-indigo-700 border border-indigo-200';
                case 'EXPIRED': return 'bg-red-50 text-red-700 border border-red-200';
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
                    resultLink.href = `/exams/${encodeURIComponent(examId)}/results/${encodeURIComponent(attempt.id)}`;
                    resultLink.classList.remove('hidden');
                }
            } catch (error) {
                console.error('Attempt detail fetch error', error);
                message.textContent = `Detail siswa gagal dimuat: ${error.message}`;
            }
        }

        document.getElementById('participant-table-body').addEventListener('click', event => {
            const button = event.target.closest('[data-attempt-id]');
            if (button) openAttemptDetail(button.dataset.attemptId, button.dataset.studentName || 'Siswa');
        });
        document.getElementById('close-attempt-detail').addEventListener('click', () => {
            document.getElementById('attempt-detail-modal').classList.add('hidden');
        });
        document.getElementById('attempt-detail-modal').addEventListener('click', event => {
            if (event.target.id === 'attempt-detail-modal') event.currentTarget.classList.add('hidden');
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') document.getElementById('attempt-detail-modal').classList.add('hidden');
        });
        document.getElementById('filter-status').onchange = () => fetchParticipants(1);
        document.getElementById('search-student').addEventListener('input', () => {
            window.clearTimeout(searchDebounce);
            searchDebounce = window.setTimeout(() => fetchParticipants(1), 300);
        });
        document.getElementById('copy-exam-token').addEventListener('click', async () => {
            if (!latestExamToken) return;
            const button = document.getElementById('copy-exam-token');
            try { await navigator.clipboard.writeText(latestExamToken); button.textContent = 'Token Tersalin'; }
            catch (error) { button.textContent = 'Gagal Menyalin'; }
            window.setTimeout(() => { button.textContent = 'Salin Token'; }, 1800);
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
