<div class="space-y-6">
    @php
        $verificationLabel = static function ($status): string {
            return match ($status) {
                'ARTIFACT_CHECKSUM_VERIFIED' => 'Terverifikasi',
                'METADATA_VERIFIED' => 'Metadata Tercatat',
                'PENDING', 'SOURCE MISSING' => 'Menunggu Verifikasi',
                default => 'Perlu Pemeriksaan',
            };
        };
        $runtimeCpReasonLabel = static fn (string $code): string => match ($code) {
            'SOURCE_UNAVAILABLE' => 'Sumber dokumen resmi belum tersedia pada registry.',
            'SOURCE_NOT_ELIGIBLE' => 'Status metadata sumber belum memenuhi prasyarat verifikasi.',
            'MANIFEST_MISSING' => 'Trusted manifest belum dikonfigurasi pada instalasi ini.',
            'MANIFEST_INVALID' => 'Konfigurasi trusted manifest tidak valid.',
            'TRUSTED_ENTRY_INVALID' => 'Identitas atau provenance dokumen belum cocok dengan manifest tepercaya.',
            'PACKAGE_INVALID' => 'Komponen paket kurikulum wajib tidak lengkap atau tidak valid.',
            'ARTIFACT_PATH_INVALID' => 'Lokasi artefak tidak memenuhi aturan keamanan penyimpanan.',
            'STORAGE_UNAVAILABLE' => 'Penyimpanan artefak belum tersedia.',
            'ARTIFACT_MISSING' => 'File artefak belum tersedia atau tidak dapat dibaca.',
            'ARTIFACT_MISMATCH' => 'Checksum byte aktual tidak cocok dengan checksum tepercaya.',
            default => 'Verifikasi belum berhasil. Periksa konfigurasi deployment dan sumber artefak.',
        };
    @endphp

    <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-2 md:flex-row md:items-center md:justify-between">
            <div>
                <h1 class="text-2xl font-bold text-navy-900">Registry Kurikulum & Referensi Resmi</h1>
                <p class="mt-1 text-sm text-textSecondary">Pendaftaran versi kurikulum resmi dan pemetaan mata pelajaran lokal pada instalasi madrasah ini.</p>
            </div>
            <span class="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">Lingkup instalasi lokal</span>
        </div>
    </section>

    @if (session()->has('message'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{{ session('message') }}</div>
    @endif

    @if($runtimeCpVerification['verified'])
        <section class="rounded-2xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-emerald-900" role="status">
            <p class="font-semibold">Byte artefak CP KMA 1503 Tahun 2025 terverifikasi saat ini</p>
            <p class="mt-1">Manifest deployment tepercaya cocok dengan byte file aktual (SHA-256: <code>{{ $runtimeCpVerification['sha256'] }}</code>). Badge registry menunjukkan status verifikasi yang tersimpan; pemeriksaan runtime ini juga memastikan byte masih cocok saat halaman dibuka.</p>
        </section>
    @else
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900" role="status">
            <p class="font-semibold">Batas verifikasi CP resmi</p>
            <p class="mt-1">Byte artefak CP KMA 1503 Tahun 2025 belum dapat diverifikasi. Metadata dan struktur fase/mata pelajaran tetap tercatat, tetapi konten CP per elemen belum boleh dianggap lengkap. Admin tidak dapat mengubah CP induk; Guru mengembangkan TP/ATP setelah CP yang sah tersedia.</p>
            <p class="mt-2"><span class="font-semibold">Kode diagnostik:</span> <code>{{ $runtimeCpVerification['reason_code'] }}</code> — {{ $runtimeCpReasonLabel($runtimeCpVerification['reason_code']) }}</p>
            <p class="mt-2 text-xs">Pemeriksaan ini fail-closed dan tidak mengubah status verifikasi di database. Admin Madrasah dengan izin khusus dapat menjalankan verifikasi eksplisit meskipun trusted manifest belum tersedia; percobaan gagal tidak mempromosikan status dan dicatat sebagai audit kegagalan.</p>
        </section>
    @endif

    @if($canVerifyCpArtifact && $kmaVersion?->source)
        <section class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-950">
            <h2 class="font-semibold">Verifikasi eksplisit artefak CP resmi</h2>
            <p class="mt-1">Tindakan ini memeriksa trusted manifest dan byte aktual KMA 1503 Tahun 2025. Status, checksum, waktu, dan aktor hanya disimpan setelah verifikasi serta audit sukses.</p>
            <form wire:submit.prevent="verifyOfficialCpArtifact('{{ $kmaVersion->id }}')" class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-start">
                <div class="min-w-0 flex-1">
                    <label for="verificationConfirmation" class="mb-1 block text-xs font-semibold">Ketik VERIFIKASI CP KMA 1503 untuk mengonfirmasi</label>
                    <input id="verificationConfirmation" wire:model="verificationConfirmation" type="text" autocomplete="off" class="w-full rounded-lg border border-blue-300 bg-white px-3 py-2 text-sm" placeholder="VERIFIKASI CP KMA 1503">
                    @error('verificationConfirmation') <p class="mt-1 text-xs text-red-700">{{ $message }}</p> @enderror
                </div>
                <button type="submit" wire:loading.attr="disabled" class="rounded-lg bg-blue-800 px-4 py-2.5 text-xs font-bold text-white hover:bg-blue-900 disabled:opacity-50">Verifikasi dan catat audit</button>
            </form>
        </section>
    @endif

    <nav class="flex flex-wrap gap-2 rounded-xl border border-cardBorder bg-white p-2" aria-label="Bagian registry kurikulum">
        <button type="button" data-registry-tab-button="mulok" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white">Mapel Muatan Lokal / Mulok</button>
        <button type="button" data-registry-tab-button="nasional" class="rounded-lg px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-gray-100">Kurikulum Nasional</button>
        <button type="button" data-registry-tab-button="regulasi" class="rounded-lg px-4 py-2 text-sm font-semibold text-navy-900 hover:bg-gray-100">Dasar Regulasi</button>
    </nav>
    <section class="space-y-3" data-registry-tab="nasional">
        <div>
            <h2 class="text-lg font-bold text-navy-900">Kurikulum Nasional — versi resmi yang tersedia</h2>
            <p class="text-xs text-textSecondary">Hanya versi resmi read-only yang dapat didaftarkan. Pendaftaran mengikat versi dan pemilik sumber untuk tenant ini.</p>
        </div>
        <div class="grid gap-4 lg:grid-cols-2">
            @forelse($versions as $version)
                @php
                    $registered = $registrations->first(fn ($registration) => $registration->multi_curriculum_version_id === $version->id && $registration->curriculum_owner_id === $version->tenant_id && $registration->status === 'ACTIVE');
                @endphp
                <article class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h3 class="font-bold text-navy-900">{{ $version->title }}</h3>
                            <p class="mt-1 text-xs text-textSecondary">{{ $version->version_code }} · Tahun efektif {{ $version->effective_year }}</p>
                        </div>
                        <span class="rounded-full border px-2.5 py-1 text-[11px] font-semibold {{ $version->source?->verification_status === 'ARTIFACT_CHECKSUM_VERIFIED' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-amber-200 bg-amber-50 text-amber-800' }}">
                            {{ $verificationLabel($version->source?->verification_status ?? 'SOURCE MISSING') }}
                        </span>
                    </div>
                    <p class="mt-3 text-xs text-textSecondary">{{ $version->source?->document_number }} — {{ $version->source?->title }}</p>
                    <p class="mt-2 text-xs text-textSecondary">Status versi: {{ $version->status === 'ACTIVE' ? 'Aktif' : 'Tidak Aktif' }} · Official: {{ $version->is_official ? 'Ya' : 'Tidak' }} · Dapat diedit: {{ $version->is_editable ? 'Ya' : 'Tidak' }}</p>
                    <div class="mt-4">
                        @if($registered)
                            <span class="inline-flex rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800">Sudah terdaftar pada instalasi ini</span>
                        @else
                            <button type="button" wire:click="registerVersion('{{ $version->id }}')" wire:loading.attr="disabled" class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50">
                                Daftarkan versi ini
                            </button>
                        @endif
                    </div>
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-cardBorder bg-white p-8 text-center text-sm text-textSecondary">Belum ada versi resmi pada registry lokal.</div>
            @endforelse
        </div>
    </section>

    <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm space-y-3" data-registry-tab="mulok">
        <div>
            <h2 class="text-lg font-bold text-navy-900">Mapel Muatan Lokal / Mulok</h2>
            <p class="mt-1 text-xs text-textSecondary">Tambahkan mapel lokal untuk instalasi madrasah ini. Data disimpan pada tabel subjects yang sudah tersedia, tanpa mengubah registry kurikulum resmi.</p>
        </div>
        <form wire:submit.prevent="createLocalMulok" class="grid gap-3 md:grid-cols-4">
            <div>
                <label class="mb-1 block text-xs font-bold text-navy-900">Kode Mulok</label>
                <input wire:model="localSubjectCode" type="text" maxlength="50" required placeholder="Contoh: BAHASA_DAERAH" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm">
                @error('localSubjectCode') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="mb-1 block text-xs font-bold text-navy-900">Nama Mata Pelajaran</label>
                <input wire:model="localSubjectName" type="text" maxlength="150" required placeholder="Contoh: Bahasa Daerah" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm">
                @error('localSubjectName') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="mb-1 block text-xs font-bold text-navy-900">Nama Singkat (opsional)</label>
                <input wire:model="localSubjectShortName" type="text" maxlength="50" placeholder="Contoh: B. Daerah" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm">
                @error('localSubjectShortName') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div class="flex items-end">
                <button type="submit" wire:loading.attr="disabled" class="w-full rounded-xl bg-emerald-700 px-4 py-2.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50">Tambah Mulok</button>
            </div>
        </form>
        <div class="border-t border-cardBorder pt-4">
            <h3 class="text-sm font-bold text-navy-900">Daftar Mulok yang sudah ditambahkan</h3>
            <div class="mt-3 flex flex-wrap gap-2">
                @forelse($subjects->where('subject_category', 'MULOK') as $mulok)
                    <span class="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-900">{{ $mulok->name }} <span class="font-normal text-emerald-700">({{ $mulok->code }})</span></span>
                @empty
                    <p class="text-xs text-textSecondary">Belum ada mata pelajaran Mulok yang ditambahkan.</p>
                @endforelse
            </div>
        </div>
    </section>

    <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm space-y-4" data-registry-tab="mulok">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 class="text-lg font-bold text-navy-900">Pemetaan mata pelajaran madrasah</h2>
                <p class="mt-1 text-xs text-textSecondary">Sinkronkan katalog mapel resmi ke instalasi ini, lalu kelola pemetaan dan penyesuaian lokal tanpa mengubah registry pusat.</p>
            </div>
            @if($selectedRegistration && $selectedRegistration->status === 'ACTIVE')
                <button type="button" wire:click="syncOfficialSubjects" wire:confirm="Sinkronkan mata pelajaran resmi ke katalog lokal madrasah? Nama mapel lokal yang sudah ada dan histori pemetaan nonaktif tidak akan ditimpa." wire:loading.attr="disabled" class="inline-flex items-center justify-center rounded-xl bg-emerald-700 px-4 py-2.5 text-xs font-bold text-white hover:bg-emerald-800 disabled:opacity-50">
                    Sinkronkan Mapel Resmi
                </button>
            @endif
        </div>

        @if($registrations->where('status', 'ACTIVE')->isNotEmpty())
            <div class="max-w-xl">
                <label class="mb-1 block text-xs font-bold text-navy-900">Versi kurikulum terdaftar</label>
                <select wire:model.live="selectedRegistrationId" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm">
                    <option value="">Pilih versi terdaftar...</option>
                    @foreach($registrations->where('status', 'ACTIVE') as $registration)
                        <option value="{{ $registration->id }}">{{ $registration->version?->title }} ({{ $registration->version?->version_code }})</option>
                    @endforeach
                </select>
            </div>

            @if($selectedRegistration)
                <form wire:submit.prevent="mapSubject" class="grid gap-3 md:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-xs font-bold text-navy-900">Mata pelajaran lokal</label>
                        <select wire:model="selectedSubjectId" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm">
                            <option value="">Pilih mapel lokal...</option>
                            @foreach($subjects as $subject)
                                <option value="{{ $subject->id }}">{{ $subject->name }} ({{ $subject->code }})</option>
                            @endforeach
                        </select>
                        @error('selectedSubjectId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-bold text-navy-900">Node mapel resmi</label>
                        <select wire:model="selectedStructureId" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm">
                            <option value="">Pilih mapel pada kurikulum...</option>
                            @foreach($availableSubjectNodes as $node)
                                <option value="{{ $node->id }}">
                                    {{ $node->title }} — {{ $node->metadata['subject_code'] ?? $node->code }}
                                </option>
                            @endforeach
                        </select>
                        @error('selectedStructureId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex items-end">
                        <button type="submit" wire:loading.attr="disabled" class="w-full rounded-lg bg-navy-900 px-4 py-2.5 text-xs font-bold text-white hover:bg-navy-800 disabled:opacity-50">Simpan pemetaan</button>
                    </div>
                </form>

                <div class="overflow-x-auto rounded-xl border border-cardBorder">
                    <table class="min-w-full divide-y divide-cardBorder text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Mapel lokal</th>
                                <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Referensi resmi</th>
                                <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Sumber</th>
                                <th class="px-4 py-3 text-right text-xs font-bold uppercase text-textSecondary">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-cardBorder bg-white">
                            @forelse($subjectMappings as $mapping)
                                <tr>
                                    <td class="px-4 py-3 font-semibold text-navy-900">{{ $mapping->subject?->name }} <span class="text-xs font-normal text-textSecondary">({{ $mapping->subject?->code }})</span></td>
                                    <td class="px-4 py-3 text-navy-900">{{ $mapping->curriculumStructure?->title }}</td>
                                    <td class="px-4 py-3 text-xs text-textSecondary">{{ $mapping->curriculumStructure?->source?->document_number }} · {{ $verificationLabel($mapping->curriculumStructure?->verification_status) }}</td>
                                    <td class="px-4 py-3 text-right">
                                        @if($mapping->status === 'ACTIVE')
                                            <button type="button" wire:click="retireMapping('{{ $mapping->id }}')" wire:confirm="Nonaktifkan pemetaan ini? Histori tetap disimpan." class="text-xs font-semibold text-red-700 hover:underline">Nonaktifkan</button>
                                        @else
                                            <span class="text-xs text-textSecondary">Tidak aktif</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-4 py-8 text-center text-sm text-textSecondary">Belum ada pemetaan mapel untuk versi ini.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        @else
            <p class="rounded-xl border border-dashed border-cardBorder bg-gray-50 p-5 text-sm text-textSecondary">Daftarkan versi kurikulum terlebih dahulu untuk mengaktifkan pemetaan mapel lokal.</p>
        @endif
    </section>

    <section class="rounded-2xl border border-cardBorder bg-white p-5 shadow-sm" data-registry-tab="regulasi">
        <details>
        <summary class="cursor-pointer text-lg font-bold text-navy-900">Dasar Regulasi & sumber referensi — tampilkan dokumen</summary>
        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full divide-y divide-cardBorder text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Dokumen</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Penerbit</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Status verifikasi</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase text-textSecondary">Sumber</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-cardBorder">
                    @foreach($sources as $source)
                        <tr>
                            <td class="px-4 py-3">
                                <p class="font-semibold text-navy-900">{{ $source->document_number }}</p>
                                <p class="mt-0.5 text-xs text-textSecondary">{{ $source->title }}</p>
                            </td>
                            <td class="px-4 py-3 text-xs text-textSecondary">{{ $source->issuer }}</td>
                            <td class="px-4 py-3 text-xs font-semibold">{{ $verificationLabel($source->verification_status) }}</td>
                            <td class="px-4 py-3 text-xs"><a href="{{ $source->source_uri }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 hover:underline">Buka dokumen/rujukan</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        </details>
    </section>
    @script
    <script>
    (() => {
        const buttons = [...document.querySelectorAll('[data-registry-tab-button]')];
        const panels = [...document.querySelectorAll('[data-registry-tab]')];
        if (!buttons.length || buttons[0].dataset.bound) return;
        buttons.forEach(button => {
            button.dataset.bound = '1';
            button.addEventListener('click', () => {
                const selected = button.dataset.registryTabButton;
                panels.forEach(panel => { panel.hidden = panel.dataset.registryTab !== selected; });
                buttons.forEach(item => {
                    item.classList.toggle('bg-emerald-700', item === button);
                    item.classList.toggle('text-white', item === button);
                    item.classList.toggle('font-bold', item === button);
                });
            });
        });
        panels.forEach(panel => { panel.hidden = panel.dataset.registryTab !== 'mulok'; });
    })();
    </script>
    @endscript
</div>
