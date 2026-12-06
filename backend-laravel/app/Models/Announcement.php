<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasUuids;

    public const AUDIENCE_ALL = 'ALL';
    public const AUDIENCE_GURU = 'GURU';
    public const AUDIENCE_SISWA = 'SISWA';

    public const ALLOWED_AUDIENCES = [
        self::AUDIENCE_ALL,
        self::AUDIENCE_GURU,
        self::AUDIENCE_SISWA,
    ];

    protected $fillable = ['message', 'target_audience', 'is_active', 'created_by'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public static function activeTickerMessages(?string $role = null): array
    {
        $query = static::query()->where('is_active', true);

        if ($role === 'GURU') {
            $query->whereIn('target_audience', [self::AUDIENCE_ALL, self::AUDIENCE_GURU]);
        } elseif ($role === 'SISWA') {
            $query->whereIn('target_audience', [self::AUDIENCE_ALL, self::AUDIENCE_SISWA]);
        }

        $messages = $query->orderBy('created_at')->pluck('message')->all();

        return $messages !== []
            ? $messages
            : ['Selamat Datang di Sistem Asesmen Berbasis Komputer (NISKALA-CBT) — Junjung Tinggi Kejujuran, Disiplin, dan Prestasi Madrasah.'];
    }
}
