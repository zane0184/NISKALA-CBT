<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><style>
@page { margin: 24mm 18mm 20mm; } body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
h1 { text-align:center; font-size:14px; margin:8px 0 16px; }
.meta,.stats,.attendance,.signatures{width:100%;border-collapse:collapse}.meta td{padding:3px 5px;vertical-align:top}
.stats{margin:12px 0}.stats td{border:1px solid #555;padding:6px;text-align:center}
.attendance th,.attendance td{border:1px solid #555;padding:5px 4px}.attendance th{background:#eee;text-align:center}
.notes{border:1px solid #777;min-height:45px;padding:7px;margin:8px 0 14px}.signatures{margin-top:28px;page-break-inside:avoid;break-inside:avoid}
.signatures tr,.signatures td{page-break-inside:avoid;break-inside:avoid}.signatures td{width:50%;text-align:center;vertical-align:top;padding:5px 12px}.signature-space{height:8px}.signature-qr{width:95px;height:95px;display:block;margin:0 auto 6px}.signature-name{width:180px;display:inline-block;text-align:left;font-weight:bold;text-decoration:underline}.signature-nip{width:180px;display:inline-block;text-align:left}
</style></head><body>
@include('reports.pdf.header')
<h1>BERITA ACARA PELAKSANAAN UJIAN</h1>
<table class="meta">
<tr><td width="22%">Nama asesmen / ujian</td><td width="2%">:</td><td>{{ $exam->title }}</td></tr>
<tr><td>Mata pelajaran</td><td>:</td><td>{{ $subjectName }}</td></tr>
<tr><td>Tanggal pelaksanaan</td><td>:</td><td>{{ ($exam->start_at ?? $printedAt)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('l, d F Y') }}</td></tr>
<tr><td>Waktu pelaksanaan</td><td>:</td><td>{{ $exam->start_at?->timezone('Asia/Jakarta')->format('H:i') ?? '-' }} s.d. {{ $exam->end_at?->timezone('Asia/Jakarta')->format('H:i') ?? '-' }} WIB</td></tr>
<tr><td>Rombel</td><td>:</td><td>{{ $rombelNames->isNotEmpty() ? $rombelNames->implode(', ') : '-' }}</td></tr>
<tr><td>Ruang ujian</td><td>:</td><td><strong>{{ $roomName ?: 'Semua Ruang' }}</strong></td></tr>
</table>
<table class="stats"><tr>
<td><strong>Terdaftar</strong><br>{{ $attendanceStats['registered'] }}</td><td><strong>Hadir</strong><br>{{ $attendanceStats['present'] }}</td>
<td><strong>Tidak hadir</strong><br>{{ $attendanceStats['absent'] }}</td><td><strong>Izin</strong><br>{{ $attendanceStats['excused'] }}</td>
<td><strong>Belum ditandai</strong><br>{{ $attendanceStats['unmarked'] }}</td></tr></table>
<p>Dengan ini dinyatakan bahwa pelaksanaan asesmen / ujian berbasis komputer telah dilaksanakan sesuai ketentuan madrasah. Daftar kehadiran peserta tercantum pada tabel berikut.</p>
<table class="attendance"><thead><tr><th width="5%">No.</th><th width="25%">Nama Peserta</th><th width="12%">Rombel</th><th width="10%">Ruang</th><th width="10%">Mode</th><th width="12%">Kehadiran</th><th width="14%">Status Attempt</th><th width="17%">Catatan</th></tr></thead><tbody>
@forelse($participants as $index => $participant)
<tr><td align="center">{{ $index + 1 }}</td><td>{{ $participant['student_name'] }}</td><td>{{ $participant['rombel_name'] }}</td><td>{{ $participant['room_name'] ?: 'Belum Diatur' }}</td><td align="center">{{ $participant['delivery_mode'] }}</td><td align="center">{{ $participant['attendance_status'] }}</td><td align="center">{{ $participant['attempt_status'] }}</td><td>{{ $participant['eligible_until'] ? 'Jadwal susulan s.d. ' . \Illuminate\Support\Carbon::parse($participant['eligible_until'])->timezone('Asia/Jakarta')->format('d/m/Y H:i') : $participant['notes'] }}</td></tr>
@empty<tr><td colspan="8" align="center">Belum ada peserta terdaftar.</td></tr>@endforelse
</tbody></table>
<p><strong>Catatan pelaksanaan:</strong></p><div class="notes">{{ $notes !== '' ? $notes : ' ' }}</div>
<table class="signatures"><tr>
<td>Mengetahui,<br>Kepala Madrasah<div class="signature-space"></div><img class="signature-qr" src="{{ $principalQrDataUri }}" width="95" height="95" alt="QR TTE Kepala Madrasah"><div class="signature-name">{{ $schoolProfile?->principal_name ?: '-' }}</div><br><div class="signature-nip">NIP. {{ $schoolProfile?->principal_nip ?: '-' }}</div></td>
<td>{{ $schoolProfile?->city ?: '-' }}, {{ $issuedAtText ?? $printedAt->locale('id')->translatedFormat('d F Y') }}<br>Pengawas / Proktor<div class="signature-space"></div><img class="signature-qr" src="{{ $proctorQrDataUri }}" width="95" height="95" alt="QR TTE Pengawas atau Proktor"><div class="signature-name">{{ $proctorName ?: '-' }}</div><br><div class="signature-nip">NIP. {{ $proctorNip ?: '-' }}</div></td>
</tr></table></body></html>