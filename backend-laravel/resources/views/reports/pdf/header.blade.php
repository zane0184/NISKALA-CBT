@php
    $letterheadProfile = \\App\\Models\\SchoolProfile::query()->first();
    $letterheadSettings = $letterheadProfile?->letterhead_settings ?? [];
    $showLetterhead = (bool) ($letterheadSettings['show_letterhead'] ?? true);
    $schoolName = $letterheadProfile?->name ?? data_get($tenant ?? null, 'name', '');
    $ownership = strtoupper((string) ($letterheadProfile?->ownership_status ?? 'NEGERI'));
    $addressParts = array_filter([
        $letterheadProfile?->address,
        filled($letterheadProfile?->village) ? (preg_match('/^(kel\\.?|desa)\\s/i', $letterheadProfile->village) ? $letterheadProfile->village : 'Kel./Desa '.$letterheadProfile->village) : null,
        filled($letterheadProfile?->district) ? (preg_match('/^kec\\.?\\s/i', $letterheadProfile->district) ? $letterheadProfile->district : 'Kec. '.$letterheadProfile->district) : null,
        $letterheadProfile?->city,
        $letterheadProfile?->province,
        $letterheadProfile?->postal_code,
    ]);
    $identityParts = array_filter([
        filled($letterheadProfile?->npsn) ? 'NPSN : '.$letterheadProfile->npsn : null,
        filled($letterheadProfile?->nsm) ? 'NSM : '.$letterheadProfile->nsm : null,
        filled($letterheadProfile?->phone) ? 'Telp : '.$letterheadProfile->phone : null,
        filled($letterheadProfile?->email) ? 'Email : '.$letterheadProfile->email : null,
        filled($letterheadProfile?->website) ? 'Website : '.$letterheadProfile->website : null,
    ]);
@endphp
<style>
    .kop-container { width:100%; margin:0 0 16px; padding:0 0 7px; }
    .kop-table { width:100%; border-collapse:collapse; border:0; }
    .kop-table td { border:0; padding:0; vertical-align:middle; }
    .kop-logo { width:15%; text-align:center; }
    .kop-logo img { max-height:76px; max-width:76px; object-fit:contain; }
    .kop-fallback { width:64px; height:64px; margin:auto; border:1px solid #333; display:table; text-align:center; }
    .kop-fallback span { display:table-cell; vertical-align:middle; font-size:12px; font-weight:bold; }
    .kop-text { width:85%; text-align:center; }
    .kop-institution { margin:0; font-size:11.5px; line-height:1.2; font-weight:bold; text-transform:uppercase; }
    .kop-name { margin:2px 0; font-size:14px; line-height:1.2; font-weight:900; letter-spacing:-.25px; text-transform:uppercase; }
    .kop-subtitle { margin:1px 0; font-size:10px; font-weight:bold; }
    .kop-address, .kop-meta, .kop-extra { margin:2px 0 0; font-size:8.5px; line-height:1.25; }
    .kop-rule { width:100%; margin-top:7px; border-top:2.5px solid #000; padding-top:1.5px; border-bottom:.8px solid #000; height:0; }
    .kop-blank { height:28mm; }
</style>
@if(!$showLetterhead)
    <div class="kop-blank"></div>
@else
    <div class="kop-container">
        <table class="kop-table">
            <tr>
                <td class="kop-logo">
                    @if(!empty($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="Logo madrasah">
                    @else
                        <div class="kop-fallback"><span>{{ $letterheadProfile?->level ?: 'LOGO' }}</span></div>
                    @endif
                </td>
                <td class="kop-text">
                    @if($ownership === 'SWASTA')
                        @if(filled($letterheadSettings['foundation'] ?? null))
                            <div class="kop-institution">{{ $letterheadSettings['foundation'] }}</div>
                        @endif
                        <div class="kop-name">{{ $schoolName }}</div>
                        @if(filled($letterheadSettings['subtitle'] ?? null))
                            <div class="kop-subtitle">{{ $letterheadSettings['subtitle'] }}</div>
                        @endif
                    @else
                        <div class="kop-institution">{{ filled($letterheadSettings['institution'] ?? null) ? $letterheadSettings['institution'] : 'KEMENTERIAN AGAMA REPUBLIK INDONESIA' }}</div>
                        @if(filled($letterheadSettings['unit'] ?? null))
                            <div class="kop-institution">{{ $letterheadSettings['unit'] }}</div>
                        @endif
                        <div class="kop-name">{{ $schoolName }}</div>
                    @endif
                    @if($addressParts !== [])
                        <div class="kop-address">{{ implode(', ', $addressParts) }}</div>
                    @endif
                    @if($identityParts !== [])
                        <div class="kop-meta">{{ implode(' | ', $identityParts) }}</div>
                    @endif
                    @if(filled($letterheadSettings['extra'] ?? null))
                        <div class="kop-extra">{{ $letterheadSettings['extra'] }}</div>
                    @endif
                </td>
            </tr>
        </table>
        <div class="kop-rule"></div>
    </div>
@endif
