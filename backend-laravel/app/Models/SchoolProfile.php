<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SchoolProfile extends Model
{
    use HasUuids, SoftDeletes;

    public const TIMEZONE_WIB = 'Asia/Jakarta';
    public const TIMEZONE_WITA = 'Asia/Makassar';
    public const TIMEZONE_WIT = 'Asia/Jayapura';

    public const ALLOWED_TIMEZONES = [
        self::TIMEZONE_WIB,
        self::TIMEZONE_WITA,
        self::TIMEZONE_WIT,
    ];

    protected $fillable = [
        'id',
        'name',
        'short_name',
        'level',
        'ownership_status',
        'nsm',
        'npsn',
        'address',
        'village',
        'district',
        'city',
        'province',
        'postal_code',
        'phone',
        'email',
        'website',
        'principal_name',
        'additional_info',
        'timezone',
        'logo_path',
        'document_logo_path',
        'favicon_path',
        'status',
        'migration_source_id',
    ];

    public static function timezoneShortLabel(?string $tz = null): string
    {
        return match ($tz ?? self::TIMEZONE_WIB) {
            self::TIMEZONE_WITA => 'WITA',
            self::TIMEZONE_WIT => 'WIT',
            default => 'WIB',
        };
    }
}
