<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;

class Announcement extends Model
{
    use HasUuids;

    protected $fillable = ['message', 'is_active', 'created_by'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public static function activeTickerMessages(): array
    {
        $messages = static::query()
            ->where('is_active', true)
            ->orderBy('created_at')
            ->pluck('message')
            ->all();

        return $messages !== []
            ? $messages
            : ['Selamat Datang di Sistem Asesmen Berbasis Komputer (NISKALA-CBT) — Junjung Tinggi Kejujuran, Disiplin, dan Prestasi Madrasah.'];
    }
}
