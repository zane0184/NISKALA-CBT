<main class="mx-auto max-w-3xl px-4 py-8">
        <section class="rounded-2xl bg-white p-6 shadow-sm">
            <p dir="auto" class="text-sm text-slate-500">{{ $student->name }}</p>
            <h2 dir="auto" class="mt-1 text-2xl font-bold">{{ $exam->title }}</h2>
            <p dir="auto" class="mt-1 text-sm text-slate-500">{{ $exam->assessment?->subject?->name ?? 'Hasil asesmen' }}</p>
            <div class="mt-6 grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs text-slate-500">Nilai</p><p class="mt-1 text-2xl font-bold">{{ number_format((float) $score->percentage, 2, ',', '.') }}%</p></div>
                <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs text-slate-500">Skor</p><p class="mt-1 text-2xl font-bold">{{ number_format((float) $score->raw_score, 2, ',', '.') }} / {{ number_format((float) $score->max_score, 2, ',', '.') }}</p></div>
                <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs text-slate-500">Status</p><p class="mt-1 text-lg font-bold {{ $score->grading_status === 'FINALIZED' ? 'text-emerald-700' : 'text-blue-700' }}">{{ $score->grading_status === 'FINALIZED' ? 'Final Guru' : 'Nilai Otomatis' }}</p></div>
            </div>
            <dl class="mt-6 space-y-2 border-t border-slate-100 pt-4 text-sm text-slate-600">
                <div class="flex justify-between gap-4"><dt>Percobaan</dt><dd>{{ $attempt->attempt_number }}</dd></div>
                <div class="flex justify-between gap-4"><dt>Mulai</dt><dd>{{ optional($attempt->started_at)->format('d/m/Y H:i:s') ?? '-' }}</dd></div>
                <div class="flex justify-between gap-4"><dt>Dikumpulkan</dt><dd>{{ optional($attempt->submitted_at)->format('d/m/Y H:i:s') ?? '-' }}</dd></div>
                <div class="flex justify-between gap-4"><dt>Penilaian final</dt><dd>{{ optional($score->finalized_at)->format('d/m/Y H:i:s') ?? '-' }}</dd></div>
            </dl>
            <p class="mt-5 rounded-xl bg-blue-50 p-4 text-sm text-blue-800">{{ $score->grading_status === 'FINALIZED' ? 'Hasil ini merupakan nilai final yang telah dipublikasikan oleh Guru.' : 'Nilai ini dihitung otomatis oleh sistem setelah ujian dikirim. Jika terdapat soal yang memerlukan pemeriksaan manual, nilai final akan diperbarui setelah Guru menyelesaikan penilaian.' }}</p>
        </section>
    </main>
