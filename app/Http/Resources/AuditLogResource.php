<?php

namespace App\Http\Resources;

use App\Models\AuditLog;
use App\Support\AuditSubject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            /** Pengguna yang melakukan aksi; null untuk proses sistem (jadwal, webhook). */
            'user' => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'username' => $this->user->username,
            ],
            /** Objek yang terkena aksi; `type` berupa nama pendek (mis. `member`, `sale`). */
            'auditable' => $this->auditable_type === null ? null : [
                'type' => AuditSubject::alias($this->auditable_type),
                'id' => $this->auditable_id,
            ],
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
