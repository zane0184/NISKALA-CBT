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
        'principal_nip',
        'additional_info',
        'timezone',
        'logo_path',
        'document_logo_path',
        'favicon_path',
        'status',
        'migration_source_id',
    ];

    /**
     * principal_nip is stored in the existing additional_info TEXT column because
     * this installation intentionally has no dedicated principal_nip column.
     * Legacy free-form additional_info values remain readable and unchanged.
     */
    public function getAdditionalInfoAttribute($value): ?string
    {
        $metadata = is_string($value) ? json_decode($value, true) : null;

        return is_array($metadata) && ($metadata['__niskala_school_profile'] ?? null) === 1
            ? ($metadata['text'] ?? null)
            : $value;
    }

    public function setAdditionalInfoAttribute($value): void
    {
        $current = $this->profileMetadata($this->attributes['additional_info'] ?? null);
        $nip = $current['principal_nip'] ?? null;
        $this->attributes['additional_info'] = $this->encodeProfileMetadata($value, $nip);
    }

    public function getPrincipalNipAttribute(): ?string
    {
        return $this->profileMetadata($this->attributes['additional_info'] ?? null)['principal_nip'] ?? null;
    }

    public function setPrincipalNipAttribute($value): void
    {
        $current = $this->profileMetadata($this->attributes['additional_info'] ?? null);

        $this->attributes['additional_info'] = $this->encodeProfileMetadata(
            $current['text'] ?? ($this->attributes['additional_info'] ?? null),
            $value
        );
    }

    private function profileMetadata($value): array
    {
        $metadata = is_string($value) ? json_decode($value, true) : null;

        return is_array($metadata) && ($metadata['__niskala_school_profile'] ?? null) === 1
            ? $metadata
            : ['text' => $value, 'principal_nip' => null];
    }

    private function encodeProfileMetadata($text, $nip): ?string
    {
        $text = is_string($text) ? $text : null;
        $nip = is_string($nip) ? trim($nip) : null;

        if ($nip === '') {
            $nip = null;
        }

        if ($nip === null) {
            return $text;
        }

        return json_encode([
            '__niskala_school_profile' => 1,
            'text' => $text,
            'principal_nip' => $nip,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function timezoneShortLabel(?string $tz = null): string
    {
        return match ($tz ?? self::TIMEZONE_WIB) {
            self::TIMEZONE_WITA => 'WITA',
            self::TIMEZONE_WIT => 'WIT',
            default => 'WIB',
        };
    }
}
