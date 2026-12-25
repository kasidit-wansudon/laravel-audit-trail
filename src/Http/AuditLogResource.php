<?php

namespace Audit\Http;

use Audit\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AuditLog */
class AuditLogResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'user' => $this->user_id === null ? null : [
                'id' => $this->user?->getKey() ?? $this->user_id,
                'name' => $this->user?->getAttribute(config('audit.user_name')),
            ],
            'auditable_type' => $this->auditable_type,
            'auditable_id' => $this->blankModel()?->getKeyType() === 'int' ? (int) $this->auditable_id : $this->auditable_id,
            'diff' => (object) $this->diff(),
            'tags' => $this->tags ?? [],
            'url' => $this->url,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
