<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><style>
@page { margin: 24mm 12mm 20mm; } body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
h1 { text-align:center; font-size:14px; line-height:1.35; margin:8px 0 10px; padding:0 8px; }
.meta,.stats,.attendance,.signatures{width:100%;border-collapse:collapse}.meta td{padding:3px 5px;vertical-align:top}
.stats{margin:12px 0}.stats td{border:1px solid #555;padding:6px;text-align:center}
.attendance th,.attendance td{border:1px solid #555;padding:5px 4px}.attendance th{background:#eee;text-align:center}
.notes{border:1px solid #777;min-height:45px;padding:7px;margin:8px 0 14px}
</style></head><body>
@include('reports.pdf.header')
<style>
/* Keep the double rule and report content aligned to the same 12mm page inset. */
.kop-container { margin-bottom:8px; padding-bottom:3px; }
.kop-rule { width:100%; box-sizing:border-box; margin-top:3px; padding-top:1px; }
.kop-meta { white-space: nowrap; }
.meta { margin-top:0; }
</style>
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
<tr><td align="center">{{ $index + 1 }}</td><td>{{ $participant['student_name'] }}</td><td>{{ $participant['rombel_name'] }}</td><td>{{ $participant['room_name'] ?: 'Belum Diatur' }}</td><td align="center">{{ $participant['delivery_mode'] }}</td><td align="center">{{ $participant['attendance_status'] }}</td><td align="center">{{ $participant['attempt_status'] }}</td><td>{{ $participant['eligible_until'] ? 'Jadwal susulan s.d. ' . \\Illuminate\\Support\\Carbon::parse($participant['eligible_until'])->timezone('Asia/Jakarta')->format('d/m/Y H:i') : $participant['notes'] }}</td></tr>
@empty<tr><td colspan="8" align="center">Belum ada peserta terdaftar.</td></tr>@endforelse
</tbody></table>
<p><strong>Catatan pelaksanaan:</strong></p><div class="notes">{{ $notes !== '' ? $notes : ' ' }}</div>
@include('reports.pdf.partials.signature-block', [
    'documentType' => 'Berita Acara Pelaksanaan Ujian',
    'examTitle' => $exam->title ?? '-',
    'subjectName' => $subjectName ?? '-',
    'className' => $rombelNames->isNotEmpty() ? $rombelNames->implode(', ') : '-',
    'signaturePrincipalName' => $schoolProfile?->principal_name ?: '-',
    'signaturePrincipalNip' => $schoolProfile?->principal_nip ?: '-',
    'signatureTeacherName' => $proctorName ?: '-',
    'signatureTeacherNip' => $proctorNip ?: '-',
    'signaturePrincipalQrDataUri' => $principalQrDataUri,
    'signatureTeacherQrDataUri' => $proctorQrDataUri,
    'signatureLeftHeading' => 'Mengetahui,',
    'signatureLeftRole' => 'Kepala Madrasah',
    'signatureRightHeading' => ($schoolProfile?->city ?: '-') . ', ' . ($issuedAtText ?? $printedAt->locale('id')->translatedFormat('d F Y')),
    'signatureRightRole' => 'Pengawas / Proktor',
    'signatureLeftQrAlt' => 'QR TTE Kepala Madrasah',
    'signatureRightQrAlt' => 'QR TTE Pengawas atau Proktor',
])</body></html>