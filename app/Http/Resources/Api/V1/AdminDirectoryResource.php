<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PRD-33: a row in the merged admin directory (full users + non-graduated children). The union
 * query yields a plain row; roles/suspension/parent are batch-enriched onto it by the controller
 * (properties prefixed `_`) to avoid N+1. Children carry `account_type = 'child'`, a `parent`
 * reference, and no email/role.
 */
class AdminDirectoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $roles = $this->_roles ?? [];

        return [
            'id' => (int) $this->id,
            'account_type' => $this->account_type,
            'blader_name' => $this->blader_name,
            'email' => $this->email,
            'role' => $roles[0] ?? null,
            'roles' => $roles,
            'is_suspended' => (bool) ($this->_is_suspended ?? false),
            'suspended_at' => $this->_suspended_at ?? null,
            'suspension_ends_at' => $this->_suspension_ends_at ?? null,
            'suspension_reason' => $this->_suspension_reason ?? null,
            'parent' => $this->_parent ?? null,
            'created_at' => $this->created_at,
        ];
    }
}
