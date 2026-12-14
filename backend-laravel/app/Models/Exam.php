<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Exam extends Model
{
    public const DELIVERY_MODE_ONLINE = 'ONLINE';
    public const DELIVERY_MODE_SEMI_ONLINE = 'SEMI_ONLINE';

    use HasUuids, HasFactory, SoftDeletes, TenantScoped;

    protected $hidden = ['token'];

    protected $fillable = [
        'assessment_id', 'title', 'instructions', 'status',
        'duration_seconds', 'start_at', 'end_at', 'timezone',
        'attempt_limit', 'shuffle_questions', 'shuffle_options',
        'show_result', 'show_correct_answer', 'allow_resume',
        'auto_submit', 'require_token', 'token', 'token_mode',
        'revision_number', 'created_by', 'published_at', 'locked_at', 'assessment_context_snapshot',
        'delivery_mode', 'require_camera', 'is_school_wide'
    ];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'published_at' => 'datetime',
        'locked_at' => 'datetime',
        'shuffle_questions' => 'boolean',
        'shuffle_options' => 'boolean',
        'require_token' => 'boolean',
        'allow_resume' => 'boolean',
        'auto_submit' => 'boolean',
        'show_result' => 'boolean',
        'show_correct_answer' => 'boolean',
        'require_camera' => 'boolean',
        'is_school_wide' => 'boolean',
        'assessment_context_snapshot' => 'array',
    ];

    /** Normalize every schedule write to the madrasah's fixed WIB clock. */
    public function setStartAtAttribute($value): void
    {
        $this->attributes['start_at'] = $this->normalizeScheduleDateTime($value);
    }

    public function setEndAtAttribute($value): void
    {
        $this->attributes['end_at'] = $this->normalizeScheduleDateTime($value);
    }

    public function setTimezoneAttribute($value): void
    {
        // Never let a client or API payload redefine the exam's official timezone.
        $this->attributes['timezone'] = 'Asia/Jakarta';
    }

    private function normalizeScheduleDateTime($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)
                ->setTimezone('Asia/Jakarta')
                ->format('Y-m-d H:i:s');
        }

        return Carbon::parse($value, 'Asia/Jakarta')
            ->setTimezone('Asia/Jakarta')
            ->format('Y-m-d H:i:s');
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function subject(): \Illuminate\Database\Eloquent\Relations\HasOneThrough
    {
        return $this->hasOneThrough(
            Subject::class,
            Assessment::class,
            'id',
            'id',
            'assessment_id',
            'subject_id'
        );
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ExamQuestionSnapshot::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(ExamParticipant::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    public function isSemiOnline(): bool
    {
        return $this->delivery_mode === self::DELIVERY_MODE_SEMI_ONLINE;
    }

    public function isOnline(): bool
    {
        return $this->delivery_mode === self::DELIVERY_MODE_ONLINE;
    }

    public function isLocked(): bool
    {
        return !is_null($this->locked_at);
    }


    public function getCardStatusAttribute(): string
    {
        if ($this->status === 'CANCELLED') return 'CANCELLED';
        if ($this->status === 'ARCHIVED') return 'ARCHIVED';
        if ($this->status === 'CLOSED') return 'COMPLETED';
        if (!$this->isLocked() || $this->status === 'DRAFT') return 'DRAFT';

        $now = now('Asia/Jakarta');
        if ($this->end_at !== null && $now->gte($this->end_at)) return 'COMPLETED';
        if ($this->start_at !== null && $now->lt($this->start_at)) return 'PUBLISHED';
        if ($this->start_at !== null && $this->end_at !== null
            && $now->gte($this->start_at) && $now->lt($this->end_at)) return 'ONGOING';

        return in_array($this->status, ['PUBLISHED', 'SCHEDULED'], true) ? 'PUBLISHED' : 'DRAFT';
    }

    public function isCompleted(): bool
    {
        $now = now('Asia/Jakarta');

        return in_array($this->status, ['CLOSED'], true)
            || ($this->status === 'PUBLISHED' && $this->locked_at !== null
                && $this->end_at !== null && $now->gte($this->end_at));
    }

    public function isCancelled(): bool
    {
        return $this->status === 'CANCELLED';
    }

    public function scopeForCardStatus($query, string $status)
    {
        $now = now('Asia/Jakarta');
        $nowForQuery = $now->format('Y-m-d H:i:s');
        return match (strtoupper($status)) {
            'DRAFT' => $query->where('status', 'DRAFT')->whereNull('locked_at'),
            'PUBLISHED' => $query->whereIn('status', ['PUBLISHED', 'SCHEDULED'])
                ->whereNotNull('locked_at')->where(function ($q) use ($nowForQuery) {
                    $q->whereNull('start_at')->orWhere('start_at', '>', $nowForQuery);
                })->where(function ($q) use ($nowForQuery) {
                    $q->whereNull('end_at')->orWhere('end_at', '>', $nowForQuery);
                }),
            'ONGOING' => $query->whereIn('status', ['PUBLISHED', 'ONGOING'])
                ->whereNotNull('locked_at')->whereNotNull('start_at')->whereNotNull('end_at')
                ->where('start_at', '<=', $nowForQuery)->where('end_at', '>', $nowForQuery),
            'COMPLETED' => $query->where(function ($q) use ($nowForQuery) {
                $q->where('status', 'CLOSED')->orWhere(function ($published) use ($nowForQuery) {
                    $published->where('status', 'PUBLISHED')->whereNotNull('locked_at')
                        ->whereNotNull('end_at')->where('end_at', '<=', $nowForQuery);
                });
            }),
            'CANCELLED' => $query->where('status', 'CANCELLED'),
            default => $query,
        };
    }

    public function getCurrentStatusAttribute(): string
    {
        if ($this->status === 'ARCHIVED') return 'ARCHIVED';
        if ($this->status === 'CLOSED') return 'CLOSED';
        if ($this->status === 'CANCELLED') return 'CANCELLED';
        if (!$this->isLocked() || $this->status === 'DRAFT') return 'DRAFT';

        $now = now('Asia/Jakarta');
        if ($now->lt($this->start_at)) return 'SCHEDULED';
        if ($now->lt($this->end_at)) return 'ONGOING';

        return 'CLOSED';
    }

    public function isOngoing(): bool
    {
        if (!$this->isLocked() || $this->status !== 'PUBLISHED') return false;

        $now = now('Asia/Jakarta');
        return $this->start_at !== null
            && $this->end_at !== null
            && $now->gte($this->start_at)
            && $now->lt($this->end_at);
    }

    public function canBeEdited(): bool
    {
        return !$this->isLocked() && $this->status === 'DRAFT';
    }

    public function canStartAttempt(): bool
    {
        return $this->isLocked() && $this->isOngoing();
    }
}
