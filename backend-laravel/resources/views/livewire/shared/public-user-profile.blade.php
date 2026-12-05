<div class="mx-auto w-full max-w-4xl px-4 py-8 sm:px-6 lg:px-8">
    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <div class="h-28 bg-gradient-to-r from-indigo-600 via-violet-600 to-sky-500"></div>

        <div class="px-6 pb-8 sm:px-8">
            <div class="-mt-14 flex flex-col items-center text-center sm:flex-row sm:items-end sm:gap-6 sm:text-left">
                <div class="flex h-28 w-28 shrink-0 items-center justify-center overflow-hidden rounded-full border-4 border-white bg-slate-100 text-3xl font-bold text-slate-600 shadow-md dark:border-slate-900 dark:bg-slate-800 dark:text-slate-200">
                    @if (!empty($profileData['avatar_url']))
                        <img src="{{ $profileData['avatar_url'] }}" alt="Foto profil {{ $profileData['name'] }}" class="h-full w-full object-cover">
                    @else
                        {{ mb_strtoupper(mb_substr(trim((string) ($profileData['name'] ?? 'P')), 0, 1)) }}
                    @endif
                </div>

                <div class="mt-4 min-w-0 flex-1 sm:mt-0 sm:pb-1">
                    <div class="flex flex-wrap items-center justify-center gap-2 sm:justify-start">
                        <h1 class="text-2xl font-bold tracking-tight text-slate-900 dark:text-white">{{ $profileData['name'] }}</h1>
                        <span class="inline-flex items-center rounded-full bg-indigo-50 px-3 py-1 text-xs font-semibold text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200">{{ $profileData['role_label'] }}</span>
                    </div>
                    <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Profil Pengguna</p>
                </div>

                <div class="mt-5 w-full sm:mt-0 sm:w-auto sm:pb-1">
                    @if ($profileData['is_self'])
                        <a href="{{ $profileData['role_label'] === 'Guru' ? '/guru/profil' : '/student/profile' }}"
                            class="inline-flex w-full items-center justify-center rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 sm:w-auto">
                            Edit Profil Saya
                        </a>
                    @else
                        <a href="{{ auth()->user()->hasExactRole('GURU') ? '/guru/dashboard' : '/student/exams' }}"
                            class="inline-flex w-full items-center justify-center rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700 sm:w-auto">
                            Kembali
                        </a>
                    @endif
                </div>
            </div>

            <section class="mt-8 rounded-xl bg-slate-50 p-5 dark:bg-slate-800/70" aria-labelledby="bio-heading">
                <h2 id="bio-heading" class="text-sm font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Status Bio</h2>
                <p class="mt-2 whitespace-pre-line text-base leading-relaxed text-slate-800 dark:text-slate-100">
                    {{ filled($profileData['bio_status']) ? $profileData['bio_status'] : 'Belum menulis status' }}
                </p>
            </section>

            @if ($profileData['role_label'] === 'Guru')
                <section class="mt-7" aria-labelledby="subjects-heading">
                    <h2 id="subjects-heading" class="text-lg font-semibold text-slate-900 dark:text-white">Mata Pelajaran yang Diampu</h2>
                    @if (count($profileData['subjects']) > 0)
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($profileData['subjects'] as $subject)
                                <span class="inline-flex items-center rounded-full border border-indigo-100 bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 dark:border-indigo-800 dark:bg-indigo-900/30 dark:text-indigo-200">{{ $subject }}</span>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Belum ada mata pelajaran aktif.</p>
                    @endif
                </section>
            @else
                <section class="mt-7" aria-labelledby="rombels-heading">
                    <h2 id="rombels-heading" class="text-lg font-semibold text-slate-900 dark:text-white">Kelas / Rombel Aktif</h2>
                    @if (count($profileData['rombels']) > 0)
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($profileData['rombels'] as $rombel)
                                <span class="inline-flex items-center rounded-full border border-emerald-100 bg-emerald-50 px-3 py-1.5 text-sm font-medium text-emerald-700 dark:border-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200">{{ $rombel }}</span>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">Belum terdaftar pada rombel aktif.</p>
                    @endif
                </section>
            @endif
        </div>
    </div>
</div>
