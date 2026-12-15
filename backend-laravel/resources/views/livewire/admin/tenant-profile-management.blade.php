<div class="space-y-6">
    <div class="bg-white border border-cardBorder rounded-2xl p-6 shadow-sm">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold text-navy-900">Profil Madrasah</h1>
                <p class="mt-1 text-sm text-textSecondary">Kelola identitas resmi madrasah untuk portal dan dokumen. Perubahan hanya berlaku pada instalasi ini.</p>
            </div>
            <span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-700">Instalasi lokal</span>
        </div>
    </div>

    @if(session()->has('message'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800" role="status">{{ session('message') }}</div>
    @endif

    <form wire:submit="save" class="space-y-6">
        <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm space-y-5">
            <div>
                <h2 class="text-base font-bold text-navy-900">Identitas resmi</h2>
                <p class="mt-1 text-xs text-textSecondary">Kode instalasi tidak dapat diubah dari halaman ini.</p>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <label for="name" class="mb-1 block text-xs font-bold text-textSecondary">Nama resmi madrasah *</label>
                    <input id="name" wire:model.blur="name" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="255">
                    @error('name')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="shortName" class="mb-1 block text-xs font-bold text-textSecondary">Nama singkat</label>
                    <input id="shortName" wire:model.blur="shortName" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="120">
                    @error('shortName')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="level" class="mb-1 block text-xs font-bold text-textSecondary">Jenjang *</label>
                    <select id="level" wire:model="level" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">
                        <option value="">Pilih jenjang</option><option value="MI">MI</option><option value="MTs">MTs</option><option value="MA">MA</option><option value="RA">RA</option>
                    </select>
                    @error('level')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="nsm" class="mb-1 block text-xs font-bold text-textSecondary">NSM (12 digit)</label>
                    <input id="nsm" inputmode="numeric" wire:model.blur="nsm" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="12">
                    @error('nsm')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="npsn" class="mb-1 block text-xs font-bold text-textSecondary">NPSN (8 digit)</label>
                    <input id="npsn" inputmode="numeric" wire:model.blur="npsn" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="8">
                    @error('npsn')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="ownershipStatus" class="mb-1 block text-xs font-bold text-textSecondary">Status madrasah *</label>
                    <select id="ownershipStatus" wire:model.live="ownershipStatus" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">
                        <option value="">Pilih status</option><option value="NEGERI">Negeri</option><option value="SWASTA">Swasta</option>
                    </select>
                    @error('ownershipStatus')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="principalName" class="mb-1 block text-xs font-bold text-textSecondary">Nama Kepala Madrasah</label>
                    <input id="principalName" wire:model.blur="principalName" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="180">
                    @error('principalName')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="principalNip" class="mb-1 block text-xs font-bold text-textSecondary">NIP Kepala Madrasah</label>
                    <input id="principalNip" wire:model.blur="principalNip" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="30" inputmode="numeric" placeholder="Opsional — kosongkan jika non-ASN, akan tercetak NIP. -">
                    <p class="mt-1 text-xs text-textSecondary">Opsional — kosongkan jika non-ASN, akan tercetak NIP. -</p>
                    @error('principalNip')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm space-y-5">
            <div><h2 class="text-base font-bold text-navy-900">Alamat dan kontak</h2><p class="mt-1 text-xs text-textSecondary">Informasi ini dapat digunakan pada kop dokumen setelah pengaturan dokumen diaktifkan.</p></div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <label for="address" class="mb-1 block text-xs font-bold text-textSecondary">Alamat lengkap *</label>
                    <textarea id="address" wire:model.blur="address" rows="3" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm"></textarea>
                    @error('address')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div><label for="village" class="mb-1 block text-xs font-bold text-textSecondary">Desa/Kelurahan</label><input id="village" wire:model.blur="village" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">@error('village')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="district" class="mb-1 block text-xs font-bold text-textSecondary">Kecamatan</label><input id="district" wire:model.blur="district" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">@error('district')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="city" class="mb-1 block text-xs font-bold text-textSecondary">Kabupaten/Kota</label><input id="city" wire:model.blur="city" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">@error('city')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="province" class="mb-1 block text-xs font-bold text-textSecondary">Provinsi</label><input id="province" wire:model.blur="province" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">@error('province')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="postalCode" class="mb-1 block text-xs font-bold text-textSecondary">Kode pos (5 digit)</label><input id="postalCode" inputmode="numeric" wire:model.blur="postalCode" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="5">@error('postalCode')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="phone" class="mb-1 block text-xs font-bold text-textSecondary">Telepon</label><input id="phone" wire:model.blur="phone" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="25">@error('phone')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="email" class="mb-1 block text-xs font-bold text-textSecondary">Email</label><input id="email" type="email" wire:model.blur="email" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="255">@error('email')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="website" class="mb-1 block text-xs font-bold text-textSecondary">Website</label><input id="website" type="url" wire:model.blur="website" placeholder="https://" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" maxlength="255">@error('website')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
            </div>
        </section>

        <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm space-y-5">
            <div>
                <h2 class="text-base font-bold text-navy-900">Pengaturan Kop Surat Laporan (PDF)</h2>
                <label class="mt-3 flex items-start gap-3 text-sm font-semibold text-navy-900">
                    <input type="checkbox" wire:model.live="showLetterhead" class="mt-1 rounded border-cardBorder">
                    <span>Tampilkan kop surat otomatis pada dokumen laporan PDF
                        <span class="mt-1 block text-xs font-normal text-textSecondary">Hilangkan centang jika madrasah/sekolah mencetak laporan di atas kertas berkop resmi fisik yang sudah tercetak.</span>
                    </span>
                </label>
            </div>
            @if($ownershipStatus === 'NEGERI')
                <div class="grid gap-4 md:grid-cols-2">
                    <div><label class="mb-1 block text-xs font-bold">Instansi Induk / Kementerian</label><input wire:model.live="letterheadInstitution" placeholder="KEMENTERIAN AGAMA REPUBLIK INDONESIA" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm"></div>
                    <div><label class="mb-1 block text-xs font-bold">Unit Kerja / Kantor Wilayah / Kab-Kota</label><input wire:model.live="letterheadUnit" placeholder="KANTOR KEMENTERIAN AGAMA KOTA/KABUPATEN ..." class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm"></div>
                </div>
            @elseif($ownershipStatus === 'SWASTA')
                <div class="grid gap-4 md:grid-cols-2">
                    <div><label class="mb-1 block text-xs font-bold">Nama Yayasan / Badan Penyelenggara</label><input wire:model.live="letterheadFoundation" placeholder="YAYASAN ..." class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm"></div>
                    <div><label class="mb-1 block text-xs font-bold">Sub-judul / Keterangan Naungan (Opsional)</label><input wire:model.live="letterheadSubtitle" placeholder="Keterangan naungan atau badan penyelenggara" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm"></div>
                </div>
            @endif
            @if($ownershipStatus === 'SWASTA')
                <div class="space-y-3 rounded-xl border border-emerald-100 bg-emerald-50/40 p-4">
                    <div>
                        <label for="letterheadTitleColor" class="mb-1 block text-xs font-bold">Warna Judul Kop (Yayasan & Nama Madrasah)</label>
                        <div class="flex flex-wrap items-center gap-3">
                            <input id="letterheadTitleColorPicker" type="color" value="{{ preg_match('/^#[0-9A-Fa-f]{6}$/', $letterheadTitleColor) ? $letterheadTitleColor : '#15803d' }}" wire:change="$set('letterheadTitleColor', $event.target.value)" class="h-10 w-14 cursor-pointer rounded border border-cardBorder">
                            <input id="letterheadTitleColor" type="text" wire:model.live="letterheadTitleColor" maxlength="7" pattern="^#[0-9A-Fa-f]{6}$" placeholder="#15803d" class="w-32 rounded-xl border border-cardBorder px-3 py-2 text-sm uppercase">
                        </div>
                        @error('letterheadTitleColor')<p class="mt-1 text-xs text-red-600">Gunakan format warna hex #RRGGBB.</p>@enderror
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="$set('letterheadTitleColor', '#15803d')" class="rounded-lg border px-3 py-1.5 text-xs font-semibold" style="color:#15803d">Hijau Madrasah</button>
                        <button type="button" wire:click="$set('letterheadTitleColor', '#1d4ed8')" class="rounded-lg border px-3 py-1.5 text-xs font-semibold" style="color:#1d4ed8">Biru</button>
                        <button type="button" wire:click="$set('letterheadTitleColor', '#991b1b')" class="rounded-lg border px-3 py-1.5 text-xs font-semibold" style="color:#991b1b">Merah Marun</button>
                        <button type="button" wire:click="$set('letterheadTitleColor', '#000000')" class="rounded-lg border px-3 py-1.5 text-xs font-semibold text-black">Hitam</button>
                    </div>
                    <label class="flex items-center gap-2 text-xs font-semibold text-navy-900">
                        <input type="checkbox" wire:model="letterheadColorRule" class="rounded border-cardBorder">
                        Gunakan warna judul untuk garis pembatas kop
                    </label>
                </div>
            @elseif($ownershipStatus === 'NEGERI')
                <p class="rounded-lg bg-gray-50 p-3 text-xs text-gray-700">Kop status Negeri otomatis menggunakan tulisan dan garis hitam standar dinas.</p>
            @endif
            <div><label class="mb-1 block text-xs font-bold">Catatan / Baris Tambahan Kop (Opsional)</label><textarea wire:model.live="letterheadExtra" rows="2" placeholder="Akreditasi, nomor rekening/SK, atau keterangan tambahan" class="w-full rounded-xl border border-cardBorder px-3 py-2 text-sm"></textarea></div>
            <div>
                <h3 class="mb-2 text-xs font-bold uppercase tracking-wide text-textSecondary">Pratinjau Langsung Kop Surat</h3>
                @php
                    $previewTitleColor = $ownershipStatus === 'SWASTA' && preg_match('/^#[0-9A-Fa-f]{6}$/', $letterheadTitleColor) ? $letterheadTitleColor : '#000000';
                    $previewLineColor = $ownershipStatus === 'SWASTA' && $letterheadColorRule ? $previewTitleColor : '#000000';
                    $previewLogoPath = \App\Models\SchoolProfile::query()->value('logo_path');
                    $previewLogoUrl = filled($previewLogoPath) ? \Illuminate\Support\Facades\Storage::disk('public')->url($previewLogoPath) : null;
                @endphp
                <div class="min-h-32 rounded-lg border border-dashed border-gray-300 bg-white p-4 text-center text-gray-900">
                    @if(!$showLetterhead)
                        <div class="py-8 text-sm text-gray-500">Mode tanpa kop surat — ruang kosong untuk kertas berkop resmi fisik.</div>
                    @else
                        <div class="flex items-center gap-3">
                            <div class="flex h-[82px] w-[92px] shrink-0 items-center justify-center">
                                @if($previewLogoUrl)
                                    <img src="{{ $previewLogoUrl }}" alt="Logo madrasah" class="h-[82px] w-[82px] object-contain">
                                @else
                                    <div class="flex h-16 w-16 items-center justify-center border border-gray-300 text-xs font-bold">{{ $level ?: 'LOGO' }}</div>
                                @endif
                            </div>
                            <div class="flex-1 text-center" style="color:#000000">
                                @if($ownershipStatus === 'NEGERI')
                                    <div class="font-bold uppercase" style="font-size:14pt;line-height:1.2;letter-spacing:.3px;margin:0">{{ $letterheadInstitution ?: 'KEMENTERIAN AGAMA REPUBLIK INDONESIA' }}</div>
                                    @if($letterheadUnit)<div class="font-bold uppercase" style="font-size:12.5pt;line-height:1.2;margin:0">{{ $letterheadUnit }}</div>@endif
                                    <div class="font-bold uppercase" style="font-size:11.5pt;line-height:1.2;margin:0">{{ $name ?: 'NAMA RESMI MADRASAH/SEKOLAH' }}</div>
                                @elseif($ownershipStatus === 'SWASTA')
                                    @if($letterheadFoundation)<div class="font-bold uppercase" style="font-size:12pt;line-height:1.2;margin:0;color:{{ $previewTitleColor }}">{{ $letterheadFoundation }}</div>@endif
                                    <div class="font-extrabold uppercase" style="font-size:15.5pt;line-height:1.18;letter-spacing:.2px;margin:0;color:{{ $previewTitleColor }}">{{ $name ?: 'NAMA RESMI MADRASAH/SEKOLAH' }}</div>
                                    @if($letterheadSubtitle)<div class="font-semibold" style="font-size:10pt;line-height:1.2;margin:0;color:{{ $previewTitleColor }}">{{ $letterheadSubtitle }}</div>@endif
                                @endif
                                <div style="font-size:9pt;line-height:1.3;margin:0;color:#000000">{{ collect([$address, $village ? (preg_match('/^(?:kel\\.?|kelurahan|desa)(?:\\s|$)/i', trim($village)) ? trim($village) : 'Kel. '.trim($village)) : null, $district ? 'Kec. '.$district : null, $city, $province, $postalCode])->filter()->implode(', ') }}</div>
                                <div style="font-size:8.5pt;line-height:1.3;color:#000000">{{ collect([$npsn ? 'NPSN: '.$npsn : null, $nsm ? 'NSM: '.$nsm : null, $phone ? 'Telp: '.$phone : null, $email, $website])->filter()->implode(' | ') }}</div>
                                @if($letterheadExtra)<div style="font-size:8.5pt;color:#000000">{{ $letterheadExtra }}</div>@endif
                            </div>
                        </div>
                        <div class="mt-3 w-full pt-[1.5px]" style="margin-top:6px;border-top:2.5px solid {{ $previewLineColor }};border-bottom:.8px solid {{ $previewLineColor }}"></div>
                    @endif
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm space-y-3">
            <h2 class="text-base font-bold text-navy-900">Informasi tambahan</h2>
            <textarea wire:model.blur="additionalInfo" rows="4" maxlength="5000" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm" placeholder="Informasi tambahan yang diperlukan pada profil madrasah"></textarea>
            @error('additionalInfo')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
        </section>


        <section class="rounded-2xl border border-cardBorder bg-white p-6 shadow-sm space-y-5">
            <div>
                <h2 class="text-base font-bold text-navy-900">Pengaturan Regional & Zona Waktu Server</h2>
                <p class="mt-1 text-xs text-textSecondary">Pilih zona waktu resmi yang digunakan pada instalasi madrasah ini.</p>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div>
                    <label for="timezone" class="mb-1 block text-xs font-bold text-textSecondary">Zona waktu madrasah *</label>
                    <select id="timezone" wire:model="timezone" class="w-full rounded-xl border border-cardBorder px-3.5 py-2.5 text-sm">
                        <option value="Asia/Jakarta">WIB — Waktu Indonesia Barat (Sumatera, Jawa, Kalbar, Kalteng — UTC+7)</option>
                        <option value="Asia/Makassar">WITA — Waktu Indonesia Tengah (Kalsel, Kaltim, Kaltara, Sulawesi, Bali, NTB, NTT — UTC+8)</option>
                        <option value="Asia/Jayapura">WIT — Waktu Indonesia Timur (Maluku, Maluku Utara, Papua — UTC+9)</option>
                    </select>
                    @error('timezone')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div x-data="{
                    timezone: $wire.entangle('timezone'),
                    clock: '',
                    clockEpoch: {{ now()->timestamp }},
                    updateClock() {
                        try {
                            this.clock = new Intl.DateTimeFormat('id-ID', {
                                timeZone: this.timezone,
                                weekday: 'long',
                                day: '2-digit',
                                month: 'long',
                                year: 'numeric',
                                hour: '2-digit',
                                minute: '2-digit',
                                second: '2-digit',
                                hourCycle: 'h23'
                            }).format(new Date(this.clockEpoch * 1000));
                        } catch (error) {
                            this.clock = 'Zona waktu tidak tersedia';
                        }
                    }
                }" x-init="updateClock(); setInterval(() => { clockEpoch += 1; updateClock(); }, 1000)" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                    <p class="text-xs font-bold uppercase tracking-wide text-emerald-800">Jam Aktif Server & Madrasah</p>
                    <p class="mt-2 text-xl font-extrabold tabular-nums text-emerald-950" x-text="clock" aria-live="off"></p>
                    <p class="mt-2 text-xs font-semibold text-emerald-800">
                        Zona aktif:
                        <span x-text="timezone === 'Asia/Makassar' ? 'WITA' : (timezone === 'Asia/Jayapura' ? 'WIT' : 'WIB')"></span>
                        <span class="font-normal">· diperbarui setiap detik</span>
                    </p>
                </div>
            </div>
            <p class="text-xs leading-relaxed text-textSecondary">Seluruh jadwal ujian, token, dan berita acara otomatis mengikuti zona waktu madrasah ini. Jam ditampilkan berdasarkan waktu perangkat dengan aturan zona waktu IANA yang dipilih.</p>
        </section>

        <div class="flex justify-end">
            <button type="submit" wire:loading.attr="disabled" class="rounded-xl bg-emerald-600 px-5 py-3 text-sm font-bold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-60">
                <span wire:loading.remove wire:target="save">Simpan Profil Madrasah</span>
                <span wire:loading wire:target="save">Menyimpan...</span>
            </button>
        </div>
    </form>
</div>
