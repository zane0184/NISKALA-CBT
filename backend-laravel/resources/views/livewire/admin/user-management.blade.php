<div class="space-y-6">
    <div class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
        <div><h1 class="text-2xl font-bold text-navy-900">Manajemen Pengguna & Akun</h1><p class="text-xs text-textSecondary mt-1">Identitas login: Admin menggunakan username, Guru menggunakan NIP/NIK, dan Siswa menggunakan NISN.</p></div>
        <a href="{{ route('admin.students.import') }}" class="bg-blue-700 hover:bg-blue-800 text-white font-bold px-4 py-2.5 rounded-xl text-xs">Import Siswa XLSX/CSV</a><a href="{{ route('admin.teachers.import') }}" class="bg-indigo-700 hover:bg-indigo-800 text-white font-bold px-4 py-2.5 rounded-xl text-xs">Import Guru XLSX/CSV</a><button wire:click="openCreateModal" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2.5 rounded-xl text-xs">+ Tambah Pengguna</button>
    </div>
    @if (session()->has('message'))<div class="bg-emerald-50 border-l-4 border-emerald-600 text-emerald-800 p-4 rounded-xl text-sm">{{ session('message') }}</div>@endif
    @if($showImportCredentials && count($importCredentials))
        <section class="bg-white border-2 border-emerald-200 rounded-2xl shadow-sm overflow-hidden">
            <div class="p-5 bg-emerald-50/70 border-b border-emerald-100 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-emerald-900">Kredensial awal {{ $importCredentialsLabel }} berhasil dibuat</h2>
                    <p class="text-xs text-emerald-800 mt-1">Kredensial tersimpan terenkripsi selama 30 menit. Unduhan dapat diulang selama periode ini atau sampai daftar ditutup.</p>
                    <p class="text-xs text-emerald-800 mt-1">Login Siswa menggunakan NISN. Simpan password awal melalui kanal yang aman.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="downloadImportCredentialsXlsx" wire:loading.attr="disabled" wire:target="downloadImportCredentialsXlsx" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-bold">Unduh Kredensial (.xlsx)</button>
                    <button type="button" onclick="window.niskalaDownloadImportCredentialsCsv()" class="px-4 py-2.5 rounded-xl border border-emerald-300 bg-white text-emerald-900 text-sm font-semibold">Unduh CSV (Browser)</button>
                    <button type="button" onclick="window.niskalaCopyAllImportCredentials()" class="px-4 py-2.5 rounded-xl border border-blue-300 bg-white text-blue-900 text-sm font-semibold">Salin Semua</button>
                    <button type="button" wire:click="clearImportCredentials" wire:confirm="Tutup daftar password sekali tampil dan hapus batch kredensial? Pastikan data sudah disimpan." class="px-4 py-2.5 rounded-xl border border-gray-300 bg-white text-gray-800 text-sm font-semibold">Tutup & Hapus</button>
                </div>
            </div>
            <div class="max-h-[480px] overflow-auto">
                <table id="import-credentials-table" class="min-w-full text-sm">
                    <thead class="sticky top-0 bg-gray-50 z-10"><tr><th class="px-4 py-3 text-left">No</th><th class="px-4 py-3 text-left">Nama Lengkap</th><th class="px-4 py-3 text-left">NISN</th><th class="px-4 py-3 text-left">Kelas/Rombel</th><th class="px-4 py-3 text-left">Username</th><th class="px-4 py-3 text-left">Password Awal</th></tr></thead>
                    <tbody class="divide-y divide-cardBorder">
                        @foreach($importCredentials as $index => $credential)
                            <tr>
                                <td class="px-4 py-3">{{ $credential['number'] ?? ($index + 1) }}</td>
                                <td class="px-4 py-3 font-semibold">{{ $credential['name'] }}</td>
                                <td class="px-4 py-3 font-mono">{{ $credential['nisn'] ?? $credential['login_identifier'] ?? '' }}</td>
                                <td class="px-4 py-3">{{ $credential['rombel'] ?? '—' }}</td>
                                <td class="px-4 py-3 font-mono">{{ $credential['username'] ?? $credential['login_identifier'] ?? '' }}</td>
                                <td class="px-4 py-3 font-mono select-all">{{ $credential['password'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="px-5 py-3 bg-amber-50 border-t border-amber-100 text-xs text-amber-900">Peringatan: jangan bagikan file atau password melalui grup publik. Berikan kredensial kepada pemilik akun melalui kanal yang aman.</div>
        </section>
        @once
            <script>
                (() => {
                    const rows = () => Array.from(document.querySelectorAll('#import-credentials-table tbody tr'))
                        .map((row) => Array.from(row.querySelectorAll('td')).map((cell) => cell.textContent.trim()))
                        .filter((row) => row.length === 6);
                    const csvCell = (value) => {
                        let text = String(value ?? '');
                        if (/^[=+@\-\t\r]/.test(text)) text = "'" + text;
                        return '"' + text.replace(/"/g, '""') + '"';
                    };
                    window.niskalaDownloadImportCredentialsCsv = () => {
                        const data = rows();
                        if (!data.length) return;
                        const headers = ['No', 'Nama Lengkap', 'NISN', 'Kelas/Rombel', 'Username', 'Password Awal'];
                        const csv = [headers, ...data].map((row) => row.map(csvCell).join(',')).join('\r\n');
                        const blob = new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8;' });
                        const url = URL.createObjectURL(blob);
                        const link = document.createElement('a');
                        link.href = url;
                        link.download = 'kredensial-import-siswa.csv';
                        document.body.appendChild(link);
                        link.click();
                        link.remove();
                        URL.revokeObjectURL(url);
                    };
                    window.niskalaCopyAllImportCredentials = async () => {
                        const text = rows().map((row) => [row[1], row[2], row[5]].join(' | ')).join('\n');
                        if (!text) return;
                        try {
                            if (navigator.clipboard && window.isSecureContext) {
                                await navigator.clipboard.writeText(text);
                            } else {
                                const input = document.createElement('textarea');
                                input.value = text;
                                input.style.position = 'fixed';
                                input.style.opacity = '0';
                                document.body.appendChild(input);
                                input.select();
                                const copied = document.execCommand('copy');
                                input.remove();
                                if (!copied) throw new Error('Clipboard tidak tersedia');
                            }
                            window.dispatchEvent(new CustomEvent('notify', { detail: { type: 'success', message: 'Seluruh kredensial berhasil disalin.' } }));
                        } catch (error) {
                            window.alert('Clipboard tidak tersedia. Silakan salin data dari tabel secara manual.');
                        }
                    };
                })();
            </script>
        @endonce
    @endif
    <div class="bg-white border border-cardBorder rounded-2xl shadow-sm overflow-hidden">
        <div class="p-4 md:p-6 border-b border-cardBorder bg-gray-50/50 space-y-3">
            <input wire:model.live="search" type="text" placeholder="Cari nama, identitas login (NIP/NIK/NISN), username, atau email..." class="w-full border border-cardBorder rounded-xl px-4 py-2 text-sm">
            <div class="flex flex-wrap gap-2" role="tablist" aria-label="Filter akun">
                <button type="button" wire:click="setRoleFilter('')" role="tab" aria-selected="{{ $roleFilter === '' ? 'true' : 'false' }}" class="px-4 py-2 rounded-lg text-sm font-semibold {{ $roleFilter === '' ? 'bg-navy-900 text-white' : 'bg-white border border-cardBorder text-textSecondary' }}">Semua Akun</button>
                <button type="button" wire:click="setRoleFilter('ADMIN_MADRASAH')" role="tab" aria-selected="{{ $roleFilter === 'ADMIN_MADRASAH' ? 'true' : 'false' }}" class="px-4 py-2 rounded-lg text-sm font-semibold {{ $roleFilter === 'ADMIN_MADRASAH' ? 'bg-navy-900 text-white' : 'bg-white border border-cardBorder text-textSecondary' }}">Admin Madrasah</button>
                <button type="button" wire:click="setRoleFilter('KAMAD')" role="tab" aria-selected="{{ $roleFilter === 'KAMAD' ? 'true' : 'false' }}" class="px-4 py-2 rounded-lg text-sm font-semibold {{ $roleFilter === 'KAMAD' ? 'bg-navy-900 text-white' : 'bg-white border border-cardBorder text-textSecondary' }}">Kepala Madrasah</button>
                <button type="button" wire:click="setRoleFilter('PENGAWAS_MADRASAH')" role="tab" aria-selected="{{ $roleFilter === 'PENGAWAS_MADRASAH' ? 'true' : 'false' }}" class="px-4 py-2 rounded-lg text-sm font-semibold {{ $roleFilter === 'PENGAWAS_MADRASAH' ? 'bg-navy-900 text-white' : 'bg-white border border-cardBorder text-textSecondary' }}">Pengawas Madrasah</button>
                <button type="button" wire:click="setRoleFilter('GURU')" role="tab" aria-selected="{{ $roleFilter === 'GURU' ? 'true' : 'false' }}" class="px-4 py-2 rounded-lg text-sm font-semibold {{ $roleFilter === 'GURU' ? 'bg-navy-900 text-white' : 'bg-white border border-cardBorder text-textSecondary' }}">Guru</button>
                <button type="button" wire:click="setRoleFilter('SISWA')" role="tab" aria-selected="{{ $roleFilter === 'SISWA' ? 'true' : 'false' }}" class="px-4 py-2 rounded-lg text-sm font-semibold {{ $roleFilter === 'SISWA' ? 'bg-navy-900 text-white' : 'bg-white border border-cardBorder text-textSecondary' }}">Siswa</button>
            </div>
        </div>
        <div class="overflow-x-auto"><table class="min-w-full divide-y divide-cardBorder"><thead class="bg-gray-50"><tr><th class="px-6 py-3 text-left text-xs font-bold uppercase">Nama & Kontak</th><th class="px-6 py-3 text-left text-xs font-bold uppercase">Identitas Login</th><th class="px-6 py-3 text-left text-xs font-bold uppercase">Peran</th><th class="px-6 py-3 text-left text-xs font-bold uppercase">Status Akun</th><th class="px-6 py-3 text-left text-xs font-bold uppercase">Login Terakhir</th><th class="px-6 py-3 text-left text-xs font-bold uppercase">Dibuat</th><th class="px-6 py-3 text-left text-xs font-bold uppercase">Aksi</th></tr></thead><tbody class="bg-white divide-y divide-cardBorder">
        @forelse($users as $user)<tr class="hover:bg-gray-50"><td class="px-6 py-4"><div class="text-sm font-bold text-navy-900">{{ $user->name }}</div><div class="text-xs text-textSecondary">{{ $user->email ?: 'Email belum diisi' }}</div></td><td class="px-6 py-4 text-xs"><div>Username akun (bukan login Guru/Siswa): <strong>{{ $user->username ?: '—' }}</strong></div>@if($user->teacherProfile)<div>NIP: {{ $user->teacherProfile->nip ? str_repeat('•', max(0, strlen($user->teacherProfile->nip) - 4)).substr($user->teacherProfile->nip, -4) : '—' }} · NIK: {{ $user->teacherProfile->nik ? str_repeat('•', max(0, strlen($user->teacherProfile->nik) - 4)).substr($user->teacherProfile->nik, -4) : '—' }}</div>@elseif($user->studentProfile)<div>NISN: <strong>{{ $user->studentProfile->nisn ? str_repeat('•', max(0, strlen($user->studentProfile->nisn) - 4)).substr($user->studentProfile->nisn, -4) : '—' }}</strong></div>@endif</td><td class="px-6 py-4">@foreach($user->roles as $role)<span class="px-2.5 py-1 text-xs font-bold rounded-md border bg-blue-50 text-blue-700 border-blue-200">{{ ['ADMIN_MADRASAH' => 'Admin Madrasah', 'KAMAD' => 'Kepala Madrasah', 'PENGAWAS_MADRASAH' => 'Pengawas Madrasah', 'GURU' => 'Guru', 'SISWA' => 'Siswa'][$role->name] ?? $role->label }}</span>@endforeach</td><td class="px-6 py-4 text-xs">@if($user->is_active)<span class="px-2 py-1 rounded-lg bg-emerald-50 text-emerald-700 font-bold">Aktif</span>@else<span class="px-2 py-1 rounded-lg bg-red-50 text-red-700 font-bold">Nonaktif</span>@endif</td><td class="px-6 py-4 text-xs font-mono">{{ $user->last_login_at?->format('Y-m-d H:i') ?: 'Belum pernah' }}</td><td class="px-6 py-4 text-xs font-mono">{{ $user->created_at?->format('Y-m-d H:i') ?: '—' }}</td><td class="px-6 py-4 text-xs"><div class="flex flex-wrap gap-2">@if($user->roles->count() === 1 && in_array($user->roles->first()->name, ['GURU', 'SISWA'], true))<button type="button" wire:click="resetUserPassword('{{ $user->id }}')" wire:confirm="Reset password akun {{ $user->name }}? Password baru hanya ditampilkan sekali." class="px-2.5 py-1 rounded-lg border border-blue-200 text-blue-700">Reset password</button>@if($user->is_active)<button type="button" wire:click="deactivateUser('{{ $user->id }}')" wire:confirm="Nonaktifkan akun {{ $user->name }}? Sesi dan token aktif akan dicabut." class="px-2.5 py-1 rounded-lg border border-red-200 text-red-700">Nonaktifkan</button>@else<button type="button" wire:click="activateUser('{{ $user->id }}')" wire:confirm="Aktifkan kembali akun {{ $user->name }}?" class="px-2.5 py-1 rounded-lg border border-emerald-200 text-emerald-700">Aktifkan</button>@endif @else<span class="text-textSecondary">—</span>@endif</div></td></tr>
        @empty<tr><td colspan="7" class="px-6 py-12 text-center text-textSecondary text-sm">Tidak ada data pengguna.</td></tr>@endforelse
        </tbody></table></div><div class="p-4 border-t border-cardBorder">{{ $users->links() }}</div>
    </div>
    @if($showOneTimePasswordModal)<div class="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-black/60"><div class="bg-white rounded-2xl shadow-2xl max-w-lg w-full p-6 space-y-4 border border-cardBorder"><h3 class="text-lg font-bold text-navy-900">Password baru berhasil direset</h3><p class="text-sm text-textSecondary">Akun: <strong>{{ $oneTimePasswordFor }}</strong>. Salin password ini dan sampaikan melalui kanal yang aman. Password tidak dapat ditampilkan kembali setelah dialog ditutup.</p><input type="text" readonly value="{{ $oneTimePassword }}" class="w-full border rounded-xl px-3.5 py-2 text-sm font-mono select-all"><div class="flex justify-end"><button type="button" wire:click="closeOneTimePasswordModal" class="px-4 py-2 text-xs font-bold text-white bg-navy-900 rounded-xl">Saya sudah menyalin</button></div></div></div>@endif
    @if($showCreateModal)<div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60"><div class="bg-white rounded-2xl shadow-2xl max-w-xl w-full p-6 space-y-4 border border-cardBorder max-h-[90vh] overflow-y-auto"><h3 class="text-lg font-bold text-navy-900">Tambah Pengguna Baru</h3><form wire:submit.prevent="createUser" class="space-y-4">
        <div><label class="block text-xs font-bold mb-1">Nama Lengkap</label><input wire:model="name" type="text" required class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('name')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        <div><label class="block text-xs font-bold mb-1">Peran</label><select wire:model.live="selectedRole" required class="w-full border rounded-xl px-3.5 py-2 text-sm"><option value="">Pilih Peran</option>@foreach($roles as $role)<option value="{{ $role->name }}">{{ $role->label }}</option>@endforeach</select>@error('selectedRole')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        <div><label class="block text-xs font-bold mb-1">Username (opsional)</label><input wire:model="username" type="text" autocomplete="off" class="w-full border rounded-xl px-3.5 py-2 text-sm" placeholder="adminmadrasah">@error('username')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        @if($selectedRole === 'GURU')
        <div><label class="block text-xs font-bold mb-1">Status Kepegawaian (wajib)</label><select wire:model.live="employmentStatus" required class="w-full border rounded-xl px-3.5 py-2 text-sm"><option value="">Pilih status kepegawaian</option><option value="PNS">PNS</option><option value="PPPK">PPPK</option><option value="HONORER">Honorer / Non-ASN</option></select>@error('employmentStatus')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        @if(in_array($employmentStatus, ['PNS', 'PPPK'], true))
        <div><label class="block text-xs font-bold mb-1">NIP (wajib, tepat 18 digit)</label><input wire:model="nip" type="text" inputmode="numeric" maxlength="18" required class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('nip')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        @elseif($employmentStatus === 'HONORER')
        <p class="text-xs text-textSecondary">NIP tidak digunakan untuk Guru Honorer. Identitas login menggunakan NIK.</p>
        @else
        <p class="text-xs text-textSecondary">Pilih status kepegawaian untuk menentukan identitas login Guru.</p>
        @endif
        <div><label class="block text-xs font-bold mb-1">NUPTK (opsional, 16 digit bila dimiliki)</label><input wire:model="nuptk" type="text" inputmode="numeric" maxlength="16" class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('nuptk')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        @if($employmentStatus === 'HONORER')
        <div><label class="block text-xs font-bold mb-1">NIK (wajib, tepat 16 digit)</label><input wire:model="nik" type="text" inputmode="numeric" maxlength="16" required class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('nik')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        @elseif(in_array($employmentStatus, ['PNS', 'PPPK'], true))
        <p class="text-xs text-textSecondary">NIK tidak digunakan untuk Guru PNS/PPPK. Identitas login menggunakan NIP.</p>
        @endif
        <p class="text-xs text-textSecondary">Guru PNS/PPPK wajib login dengan NIP 18 digit. Guru Honorer wajib login dengan NIK 16 digit. NUPTK bersifat tambahan dan bukan pengganti identitas login.</p>
        @endif
        @if($selectedRole === 'SISWA')<div><label class="block text-xs font-bold mb-1">NISN (10 digit)</label><input wire:model="nisn" type="text" maxlength="10" required class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('nisn')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>@endif
        <div><label class="block text-xs font-bold mb-1">Email Kontak / Pemulihan (opsional)</label><input wire:model="email" type="email" class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('email')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        <div><label class="block text-xs font-bold mb-1">Password (minimal 8 karakter)</label><input wire:model="password" type="password" minlength="8" required autocomplete="new-password" class="w-full border rounded-xl px-3.5 py-2 text-sm">@error('password')<span class="text-red-500 text-xs">{{ $message }}</span>@enderror</div>
        <div class="flex justify-end gap-3 pt-3 border-t border-cardBorder"><button type="button" wire:click="$set('showCreateModal', false)" class="px-4 py-2 text-xs font-bold rounded-xl bg-gray-100">Batal</button><button type="submit" class="px-4 py-2 text-xs font-bold text-white bg-emerald-600 rounded-xl">Simpan Pengguna</button></div>
    </form></div></div>@endif
</div>
