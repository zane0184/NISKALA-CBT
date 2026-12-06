<?php

namespace App\Services;

use App\Data\Audit\AuditActor;
use App\Models\AuditLog;
use App\Models\User;
use LogicException;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;

class AuditService
{
    public function log(string $action, string $entityType, ?string $entityId = null, ?array $oldValues = null, ?array $newValues = null, ?AuditActor $actor = null): void
    {
        $user = auth()->user();
        if ($actor === null) {
            if (!$user instanceof User) {
                throw new LogicException('An explicit SYSTEM or INSTALLER actor is required when no user is authenticated.');
            }
            $actor = AuditActor::user($user);
        }

        $legacyTenantId = $user instanceof User ? $user->tenant_id : null;
        if ($legacyTenantId === null && $actor->userId !== null) {
            $legacyTenantId = User::query()->whereKey($actor->userId)->value('tenant_id');
        }

        $sanitizer = app(AuditPayloadSanitizer::class);

        AuditLog::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $legacyTenantId,
            'user_id' => $actor->userId,
            'actor_type' => $actor->type,
            'actor_name_snapshot' => $actor->nameSnapshot,
            'actor_role_snapshot' => $actor->roleSnapshot,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $sanitizer->sanitizeForEvent($action, $entityType, $oldValues),
            'new_values' => $sanitizer->sanitizeForEvent($action, $entityType, $newValues),
            'ip_address' => $sanitizer->anonymizeIpAddress(Request::ip()),
            'user_agent' => $sanitizer->fingerprintUserAgent(Request::userAgent()),
            'created_at' => now(),
        ]);
    }
}
