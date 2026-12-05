<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 12mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #172033; font-size: 9px; }
        h1 { text-align: center; font-size: 16px; margin: 0 0 4px; letter-spacing: .5px; }
        .school, .exam { text-align: center; margin: 0 0 3px; }
        .exam { color: #475569; margin-bottom: 12px; }
        .cards { width: 100%; border-collapse: separate; border-spacing: 8px 8px; }
        .card { width: 50%; border: 1px dashed #64748b; padding: 9px; vertical-align: top; }
        .card-title { font-size: 10px; font-weight: bold; text-align: center; border-bottom: 1px solid #cbd5e1; padding-bottom: 5px; margin-bottom: 6px; }
        .identity { width: 100%; border-collapse: collapse; }
        .identity td { padding: 3px 2px; vertical-align: top; }
        .identity td:first-child { width: 36%; color: #475569; }
        .password { font-family: DejaVu Sans Mono, monospace; font-size: 14px; font-weight: bold; letter-spacing: 1px; color: #0f172a; }
        .username { font-family: DejaVu Sans Mono, monospace; font-weight: bold; }
        .footer { border-top: 1px solid #cbd5e1; padding-top: 5px; margin-top: 7px; font-size: 7px; color: #475569; text-align: center; }
    </style>
</head>
<body>
    <p class="school">{{ $schoolProfile?->school_name ?: ($tenant->school_name ?? 'Madrasah') }}</p>
    <h1>KARTU LOGIN PESERTA UJIAN</h1>
    <p class="exam">{{ $exam->title }}</p>
    <table class="cards">
        @foreach(array_chunk($cards, 2) as $cardRow)
            <tr>
                @foreach($cardRow as $card)
                    <td class="card">
                        <div class="card-title">KARTU AKSES PESERTA</div>
                        <table class="identity">
                            <tr><td>Nama Peserta</td><td>: <strong>{{ $card['full_name'] }}</strong></td></tr>
                            <tr><td>NIS / NISN</td><td>: {{ $card['nis'] }} / {{ $card['nisn'] }}</td></tr>
                            <tr><td>Kelas / Rombel</td><td>: {{ $card['rombel_name'] }}</td></tr>
                            <tr><td>Ruang Ujian</td><td>: {{ $card['room_name'] }}</td></tr>
                            <tr><td>Username Login</td><td>: <span class="username">{{ $card['username'] }}</span></td></tr>
                            <tr><td>Password Sementara</td><td>: <span class="password">{{ $card['plainPassword'] }}</span></td></tr>
                        </table>
                        <div class="footer">Kartu bersifat rahasia. Segera login dan periksa kesesuaian data sebelum ujian dimulai.</div>
                    </td>
                @endforeach
                @if(count($cardRow) === 1)
                    <td class="card"></td>
                @endif
            </tr>
        @endforeach
    </table>
</body>
</html>
