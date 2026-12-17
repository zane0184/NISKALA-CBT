@php
    $letterheadProfile = \App\Models\SchoolProfile::query()->first();
    $letterheadSettings = $letterheadProfile?->letterhead_settings ?? [];
    $showLetterhead = (bool) ($letterheadSettings['show_letterhead'] ?? true);
    $schoolName = $letterheadProfile?->name ?? data_get($tenant ?? null, 'name', '');
    $ownership = strtoupper((string) ($letterheadProfile?->ownership_status ?? 'NEGERI'));
    $addressParts = array_filter([
        $letterheadProfile?->address,
        filled($letterheadProfile?->village) ? (preg_match('/^(?:kel\\.?|kelurahan|desa)(?:\\s|$)/i', trim($letterheadProfile->village)) ? trim($letterheadProfile->village) : 'Kel. '.trim($letterheadProfile->village)) : null,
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
@php
    $titleColor = strtoupper($ownership) === 'SWASTA' ? ($letterheadSettings['title_color'] ?? '#15803d') : '#000000';
    $titleColor = is_string($titleColor) && preg_match('/^#[0-9A-Fa-f]{6}$/', $titleColor) ? $titleColor : '#15803d';
    $lineColor = strtoupper($ownership) === 'SWASTA' && (bool) ($letterheadSettings['color_rule'] ?? true) ? $titleColor : '#000000';
@endphp
<style>
    .kop-container { width:100%; margin:0 0 15px; padding:0 0 6px; color:#000000; }
    .kop-table { width:100%; border-collapse:collapse; border:0; table-layout:fixed; }
    .kop-table td { border:0; padding:0; vertical-align:middle; }
    .kop-logo { width:88px; min-width:88px; text-align:center; }
    /* Portrait-only overrides; default and landscape output keep the existing rules. */
    .kop-portrait .kop-logo { width:76px; min-width:76px; }
    .kop-portrait .kop-logo img { width:64px; height:64px; max-width:64px; max-height:64px; }
    .kop-portrait .kop-fallback { width:58px; height:58px; }
    .kop-logo img { display:block; width:76px; height:76px; max-width:76px; max-height:76px; margin:0 auto; object-fit:contain; }
    .kop-fallback { width:64px; height:64px; margin:auto; border:1px solid #333; display:table; text-align:center; }
    .kop-fallback span { display:table-cell; vertical-align:middle; font-size:12px; font-weight:bold; }
    .kop-text { width:auto; text-align:center; color:#000000; }
    .kop-institution { margin:0; font-size:12.5pt; line-height:1.16; font-weight:700; text-transform:uppercase; color:#000000; }
    .kop-name { margin:0; font-size:11.5pt; line-height:1.16; font-weight:700; letter-spacing:0; text-transform:uppercase; color:#000000; }
    .kop-subtitle { margin:0; font-size:10pt; line-height:1.18; font-weight:600; }
    .kop-address { margin:1px 0 0; font-size:9pt; line-height:1.2; font-weight:400; color:#000000; overflow-wrap:break-word; }
    .kop-meta, .kop-extra { margin:2px 0 0; font-size:7pt; line-height:1.15; font-weight:400; color:#000000; }
    .kop-meta { white-space:nowrap; letter-spacing:-.12px; }
    .kop-portrait .kop-meta { white-space:normal; overflow-wrap:anywhere; word-wrap:break-word; letter-spacing:0; line-height:1.25; }
    .kop-portrait .kop-address, .kop-portrait .kop-extra { overflow-wrap:anywhere; word-wrap:break-word; }
    .kop-extra { overflow-wrap:break-word; }
    .kop-government .kop-institution:first-child { font-size:14pt; letter-spacing:.3px; }
    .kop-government .kop-institution + .kop-institution { font-size:12.5pt; }
    .kop-private .kop-institution { font-size:12pt; line-height:1.16; }
    .kop-private .kop-name { font-size:15.5pt; line-height:1.14; font-weight:800; letter-spacing:.2px; }
    .kop-private .kop-subtitle { font-size:10pt; font-weight:600; }
    .kop-rule { width:100%; margin-top:6px; padding-top:1.5px; height:0; }
    .kop-blank { height:28mm; }
</style>
@if(!$showLetterhead)
    <div class="kop-blank"></div>
@else
    <div class="kop-container {{ $ownership === 'SWASTA' ? 'kop-private' : 'kop-government' }} {{ ($letterheadVariant ?? 'default') === 'portrait' ? 'kop-portrait' : '' }}">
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
                            <div class="kop-institution" style="color:{{ $titleColor }}">{{ $letterheadSettings['foundation'] }}</div>
                        @endif
                        <div class="kop-name" style="color:{{ $titleColor }}">{{ $schoolName }}</div>
                        @if(filled($letterheadSettings['subtitle'] ?? null))
                            <div class="kop-subtitle" style="color:{{ $titleColor }}">{{ $letterheadSettings['subtitle'] }}</div>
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
        <div class="kop-rule" style="border-top:2.5px solid {{ $lineColor }};border-bottom:.8px solid {{ $lineColor }}"></div>
    </div>
@endif
