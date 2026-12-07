<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Models\PlatformAuditLog;

/**
 * Persists sanitized Super Admin audit log entries across /backoffice operations without ever recording secret keys.
 */
class PlatformAuditLogService
{
    /**
     * Sensitive metadata keys that must never be stored in platform_audit_logs.
     *
     * @var list<string>
     */
    private const FORBIDDEN_KEYS = [
        'server_key',
        'midtrans_server_key',
        'password',
        'password_confirmation',
        'fonnte_token',
        'secret',
        'token',
    ];

    /**
     * Record a Super Admin audit log entry safely.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $action,
        string $summary,
        ?Model $subject = null,
        array $metadata = [],
        ?User $actor = null,
    ): ?PlatformAuditLog {
        if (! Schema::hasTable('platform_audit_logs')) {
            return null;
        }

        $resolvedActor = $actor ?? (Auth::user() instanceof User ? Auth::user() : null);
        $ipAddress = app()->runningInConsole() ? null : request()->ip();

        return PlatformAuditLog::query()->create([
            'admin_user_id' => $resolvedActor?->getKey(),
            'action' => trim($action),
            'subject_type' => $subject !== null ? class_basename($subject) : null,
            'subject_id' => $subject !== null && is_numeric($subject->getKey()) ? (int) $subject->getKey() : null,
            'summary' => mb_substr(trim($summary), 0, 255),
            'metadata' => $metadata !== [] ? $this->sanitizeMetadata($metadata) : null,
            'ip_address' => $ipAddress,
            'created_at' => now(),
        ]);
    }

    /**
     * Recursively strip sensitive credential keys before persisting metadata JSON.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizeMetadata(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if (in_array($normalizedKey, self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitizeMetadata($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
