<div class="space-y-6">
    @php
        $sourceRombel = $rombels->firstWhere('id', $sourceRombelId);
        $targetAcademicYearName = null;
        if ($tab === 'promote' && preg_match('/^(\\d{4})\\/(\\d{4})$/', (string) ($sourceRombel->academic_year_name ?? ''), $yearParts)) {
            $targetAcademicYearName = ((int) $yearParts[1] + 1).'/'.((int) $yearParts[2] + 1);
        }
        $targetRombels = $tab === 'promote'
            ? $rombels->where('academic_year_name', $targetAcademicYearName)->values()
            : $rombels;
    @endphp
    <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700">Administrasi Akademik</p>
        <h1 class="mt-1 text-2xl font-bold text-navy-900">Kenaikan Kelas, Pindah Rombel &amp; Alumni</h1>
        <p class="mt-2 text-sm text-textSecondary">Kelola perpindahan siswa dengan riwayat keanggotaan rombel tetap tersimpan. Perubahan status akan menonaktifkan akun untuk alumni, mutasi keluar, dan siswa nonaktif.</p>
    </section>

    <div class="flex flex-wrap gap-2" role="tablist" aria-label="Operasi lifecycle siswa">
        <button type="button" wire:click="setTab('move')" class="rounded-xl px-4 py-2 text-sm font-bold {{ $tab === 'move' ? 'bg-navy-900 text-white' : 'border border-cardBorder bg-white text-navy-900' }}">Pindah Rombel</button>
        <button type="button" wire:click="setTab('promote')" class="rounded-xl px-4 py-2 text-sm font-bold {{ $tab === 'promote' ? 'bg-navy-900 text-white' : 'border border-cardBorder bg-white text-navy-900' }}">Naik Kelas Massal</button>
        <button type="button" wire:click="setTab('lifecycle')" class="rounded-xl px-4 py-2 text-sm font-bold {{ $tab === 'lifecycle' ? 'bg-navy-900 text-white' : 'border border-cardBorder bg-white text-navy-900' }}">Kelulusan / Mutasi / Status</button>
    </div>

    <section class="space-y-4 rounded-2xl border border-cardBorder bg-white p-5 shadow-sm">
        <div class="grid gap-3 md:grid-cols-2">
            <div>
                <label for="sourceRombelId" class="mb-1 block text-xs font-bold text-navy-900">{{ $tab === 'lifecycle' ? 'Filter Rombel (opsional)' : 'Rombel Asal' }}</label>
                <select id="sourceRombelId" wire:model.live="sourceRombelId" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                    <option value="">Semua rombel</option>
                    @foreach($rombels as $rombel)
                        <option value="{{ $rombel->id }}">{{ $rombel->name }} — {{ $rombel->academic_year_name ?: 'Tahun ajaran —' }}</option>
                    @endforeach
                </select>
                @error('sourceRombelId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            @if($tab !== 'lifecycle')
                <div>
                    <label for="targetRombelId" class="mb-1 block text-xs font-bold text-navy-900">{{ $tab === 'promote' ? 'Rombel Tujuan (Tahun Ajaran Berikutnya)' : 'Rombel Tujuan' }}</label>
                    <select id="targetRombelId" wire:model="targetRombelId" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="">Pilih rombel tujuan</option>
                        @if($tab === 'promote' && !$sourceRombelId)
                            <option value="" disabled>Pilih rombel asal terlebih dahulu</option>
                        @elseif($tab === 'promote' && $targetRombels->isEmpty())
                            <option value="" disabled>Belum ada rombel pada tahun ajaran {{ $targetAcademicYearName ?: 'berikutnya' }}</option>
                        @endif
                        @foreach($targetRombels as $rombel)
                            <option value="{{ $rombel->id }}">{{ $rombel->name }} — {{ $rombel->academic_year_name ?: 'Tahun ajaran —' }}</option>
                        @endforeach
                    </select>
                    @error('targetRombelId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            @else
                <div>
                    <label for="statusFilter" class="mb-1 block text-xs font-bold text-navy-900">Status siswa</label>
                    <select id="statusFilter" wire:model.live="statusFilter" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="ACTIVE">Aktif</option>
                        <option value="GRADUATED">Lulus / Alumni</option>
                        <option value="TRANSFERRED">Mutasi</option>
                        <option value="INACTIVE">Nonaktif</option>
                    </select>
                </div>
            @endif
        </div>

        @if($tab === 'lifecycle')
            <div class="grid gap-3 md:grid-cols-2">
                <div>
                    <label for="targetStatus" class="mb-1 block text-xs font-bold text-navy-900">Ubah status menjadi</label>
                    <select id="targetStatus" wire:model="targetStatus" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm">
                        <option value="GRADUATED">Lulus / Alumni</option>
                        <option value="TRANSFERRED">Mutasi keluar</option>
                        <option value="INACTIVE">Nonaktif</option>
                        <option value="ACTIVE">Aktif kembali</option>
                    </select>
                </div>
                <div>
                    <label for="reason" class="mb-1 block text-xs font-bold text-navy-900">Alasan / keterangan (opsional)</label>
                    <input id="reason" wire:model="reason" maxlength="255" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm" placeholder="Contoh: Lulus tahun ajaran 2026/2027">
                </div>
            </div>
        @elseif($tab === 'move')
            <div>
                <label for="moveReason" class="mb-1 block text-xs font-bold text-navy-900">Alasan perpindahan (opsional)</label>
                <input id="moveReason" wire:model="reason" maxlength="255" class="w-full rounded-xl border border-cardBorder px-3 py-2.5 text-sm" placeholder="Contoh: Penyesuaian rombel">
            </div>
        @endif

        <div class="flex flex-col gap-3 sm:flex-row">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Cari nama siswa atau NISN..." class="min-w-0 flex-1 rounded-xl border border-cardBorder px-4 py-2.5 text-sm">
            <button type="button" wire:click="selectAllVisible" class="rounded-xl border border-cardBorder px-4 py-2.5 text-xs font-bold text-navy-900 hover:bg-gray-50">Pilih semua hasil</button>
            <button type="button" wire:click="clearSelection" class="rounded-xl border border-cardBorder px-4 py-2.5 text-xs font-bold text-textSecondary hover:bg-gray-50">Kosongkan pilihan</button>
        </div>

        @error('selectedStudentProfileIds') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
        @error('selectedStudentProfileIds.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

        <div class="overflow-x-auto rounded-xl border border-cardBorder">
            <table class="min-w-full divide-y divide-cardBorder">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="w-12 px-4 py-3 text-left text-xs font-bold uppercase">Pilih</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase">Nama Siswa</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase">NISN</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase">Rombel</th>
                        <th class="px-4 py-3 text-left text-xs font-bold uppercase">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-cardBorder bg-white">
                    @forelse($students as $student)
                        <tr wire:key="student-lifecycle-{{ $student->id }}">
                            <td class="px-4 py-3"><input type="checkbox" wire:model.live="selectedStudentProfileIds" value="{{ $student->id }}" aria-label="Pilih {{ $student->full_name }}" class="h-4 w-4 rounded border-gray-300 text-emerald-600"></td>
                            <td class="px-4 py-3 text-sm font-semibold text-navy-900">{{ $student->full_name }}</td>
                            <td class="px-4 py-3 text-xs text-textSecondary">{{ $student->nisn ?: '—' }}</td>
                            <td class="px-4 py-3 text-xs">
                                @php($activeRombels = $student->rombels->filter(fn ($rombel) => ($rombel->pivot->membership_status ?? 'ACTIVE') === 'ACTIVE'))
                                @forelse($activeRombels as $rombel)
                                    <span class="mb-1 mr-1 inline-flex rounded-md border border-blue-100 bg-blue-50 px-2 py-1 text-blue-700">{{ $rombel->name }} · {{ $rombel->academicYear?->name ?? '—' }}</span>
                                @empty
                                    <span class="text-textSecondary">Belum ada rombel aktif</span>
                                @endforelse
                            </td>
                            <td class="px-4 py-3 text-xs">
                                @php($status = $student->status ?: 'ACTIVE')
                                <span class="inline-flex rounded-full px-2.5 py-1 font-bold {{ $status === 'ACTIVE' ? 'bg-emerald-50 text-emerald-700' : ($status === 'GRADUATED' ? 'bg-blue-50 text-blue-700' : 'bg-amber-50 text-amber-700') }}">{{ ['ACTIVE' => 'Aktif', 'GRADUATED' => 'Lulus', 'TRANSFERRED' => 'Mutasi', 'INACTIVE' => 'Nonaktif'][$status] ?? $status }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-10 text-center text-sm text-textSecondary">Tidak ada siswa sesuai filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex flex-col gap-3 border-t border-cardBorder pt-4 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-xs text-textSecondary">{{ count($selectedStudentProfileIds) }} siswa dipilih · Maksimal 500 siswa per proses</p>
            <div class="flex flex-wrap gap-2">
                @if($tab === 'move')
                    <button type="button" wire:click="moveSelected" wire:confirm="Pindahkan siswa terpilih ke rombel tujuan? Riwayat rombel lama akan tetap disimpan." class="rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-emerald-700">Pindahkan Siswa</button>
                @elseif($tab === 'promote')
                    <button type="button" wire:click="promoteSelected" wire:confirm="Proses kenaikan kelas siswa terpilih ke rombel dan tahun ajaran tujuan?" class="rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-emerald-700">Proses Naik Kelas</button>
                @else
                    <button type="button" wire:click="updateLifecycleStatus" wire:confirm="Ubah status siswa terpilih? Jika menjadi Lulus, Mutasi, atau Nonaktif, akun akan dinonaktifkan dan sesi dicabut." class="rounded-xl bg-amber-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-amber-700">Perbarui Status Siswa</button>
                @endif
            </div>
        </div>
        {{ $students->links() }}
    </section>
</div>
