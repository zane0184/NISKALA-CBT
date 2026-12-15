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
        return $this->extractPlainText($value);
    }

    public function setAdditionalInfoAttribute($value): void
    {
        $current = $this->profileMetadata($this->attributes['additional_info'] ?? null);
        $nip = $current['principal_nip'] ?? null;
        $this->attributes['additional_info'] = $this->encodeProfileMetadata(
            $this->extractPlainText($value),
            $nip,
            $current['letterhead'] ?? null,
            $current['supervisor_profiles'] ?? [],
            $current['principal_employment_status'] ?? null
        );
    }

    public function getLetterheadSettingsAttribute(): array
    {
        return $this->profileMetadata($this->attributes['additional_info'] ?? null)['letterhead'] ?? [
            'show_letterhead' => true,
            'institution' => '',
            'unit' => '',
            'foundation' => '',
            'subtitle' => '',
            'extra' => '',
        ];
    }

    public function setLetterheadSettingsAttribute($value): void
    {
        $current = $this->profileMetadata($this->attributes['additional_info'] ?? null);
        $current['letterhead'] = is_array($value) ? $value : [];
        $this->attributes['additional_info'] = $this->encodeProfileMetadata(
            $current['text'] ?? null,
            $current['principal_nip'] ?? null,
            $current['letterhead'],
            $current['supervisor_profiles'] ?? [],
            $current['principal_employment_status'] ?? null
        );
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
            $value,
            $current['letterhead'] ?? null,
            $current['supervisor_profiles'] ?? [],
            $current['principal_employment_status'] ?? null
        );
    }

    public function principalEmploymentStatus(): ?string
    {
        return $this->profileMetadata($this->attributes['additional_info'] ?? null)['principal_employment_status'] ?? null;
    }

    public function setPrincipalProfile(?string $nip, ?string $employmentStatus): void
    {
        $current = $this->profileMetadata($this->attributes['additional_info'] ?? null);
        $this->attributes['additional_info'] = $this->encodeProfileMetadata(
            $current['text'] ?? null,
            $nip,
            $current['letterhead'] ?? null,
            $current['supervisor_profiles'] ?? [],
            $employmentStatus
        );
    }

    public function supervisorProfileData(string $userId): array
    {
        return $this->profileMetadata($this->attributes['additional_info'] ?? null)['supervisor_profiles'][$userId] ?? [];
    }

    public function setSupervisorProfile(string $userId, ?string $nip, ?string $employmentStatus): void
    {
        $current = $this->profileMetadata($this->attributes['additional_info'] ?? null);
        $supervisors = $current['supervisor_profiles'] ?? [];
        if ($nip === null && $employmentStatus === null) {
            unset($supervisors[$userId]);
        } else {
            $supervisors[$userId] = [
                'nip' => $nip,
                'employment_status' => $employmentStatus,
            ];
        }

        $this->attributes['additional_info'] = $this->encodeProfileMetadata(
            $current['text'] ?? null,
            $current['principal_nip'] ?? null,
            $current['letterhead'] ?? null,
            $supervisors,
            $current['principal_employment_status'] ?? null
        );
    }

    private function profileMetadata($value): array
    {
        $metadata = is_string($value) ? json_decode($value, true) : null;

        if (is_array($metadata) && ($metadata['__niskala_school_profile'] ?? null) === 1) {
            $metadata['text'] = $this->extractPlainText($metadata['text'] ?? null);

            return $metadata;
        }

        return [
            'text' => $this->extractPlainText($value),
            'principal_nip' => null,
            'principal_employment_status' => null,
            'supervisor_profiles' => [],
            'letterhead' => null,
        ];
    }

    /**
     * Unwrap legacy or accidentally nested profile envelopes without treating
     * arbitrary JSON text as internal metadata.
     */
    private function extractPlainText($value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        while (true) {
            $decoded = json_decode($value, true);

            if (! is_array($decoded) || ($decoded['__niskala_school_profile'] ?? null) !== 1) {
                return $value;
            }

            $value = $decoded['text'] ?? '';
            if (! is_string($value)) {
                return null;
            }
        }
    }

    private function encodeProfileMetadata(
        $text,
        $nip,
        ?array $letterhead = null,
        array $supervisorProfiles = [],
        ?string $principalEmploymentStatus = null
    ): ?string
    {
        $text = $this->extractPlainText($text);
        $nip = is_string($nip) ? trim($nip) : null;

        if ($nip === '') {
            $nip = null;
        }

        if ($nip === null && $letterhead === null && $supervisorProfiles === [] && $principalEmploymentStatus === null) {
            return $text;
        }

        return json_encode([
            '__niskala_school_profile' => 1,
            'text' => $text,
            'principal_nip' => $nip,
            'principal_employment_status' => $principalEmploymentStatus,
            'supervisor_profiles' => $supervisorProfiles,
            'letterhead' => $letterhead,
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
