<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamParticipant extends Model
{
    use HasUuids, HasFactory, TenantScoped;

    public const ATTENDANCE_UNMARKED = 'UNMARKED';
    public const ATTENDANCE_PRESENT = 'PRESENT';
    public const ATTENDANCE_ABSENT = 'ABSENT';
    public const ATTENDANCE_EXCUSED = 'EXCUSED';

    protected $fillable = [
        'exam_id', 'user_id', 'status', 'eligible_from',
        'eligible_until', 'attempt_limit_override', 'delivery_mode_override',
        'attendance_status', 'attendance_marked_at', 'attendance_marked_by',
        'roster_snapshot', 'room_name'
    ];

    protected $casts = [
        'eligible_from' => 'datetime',
        'eligible_until' => 'datetime',
        'attempt_limit_override' => 'integer',
        'attendance_marked_at' => 'datetime',
        'roster_snapshot' => 'array',
    ];

    public function resolveEffectiveDeliveryMode(?Exam $exam = null): string
    {
        $exam ??= $this->exam;

        if (in_array($this->delivery_mode_override, ['ONLINE', 'SEMI_ONLINE'], true)) {
            return $this->delivery_mode_override;
        }

        return in_array($exam?->delivery_mode, ['ONLINE', 'SEMI_ONLINE'], true)
            ? $exam->delivery_mode
            : 'SEMI_ONLINE';
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class, 'participant_id');
    }
}
