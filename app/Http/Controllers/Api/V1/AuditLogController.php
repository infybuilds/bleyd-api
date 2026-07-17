<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAuditLogsRequest;
use App\Http\Resources\Api\V1\AuditLogResource;
use App\Models\AuditLog;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AuditLogController extends Controller
{
    public function index(IndexAuditLogsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $query = AuditLog::query()->with('actor');

        // "Admin Log" lens: only entries attributable to an admin/moderator actor.
        if (($filters['scope'] ?? 'all') === 'admin') {
            $query->whereIn('actor_role', ['admin', 'moderator']);
        }

        foreach (['actor_user_id', 'action', 'subject_type', 'subject_id'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }

        if (array_key_exists('from', $filters)) {
            $query->where('created_at', '>=', $filters['from']);
        }

        if (array_key_exists('to', $filters)) {
            $query->where('created_at', '<=', $filters['to']);
        }

        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));

        return AuditLogResource::collection(
            $query->orderByDesc('id')->paginate($perPage)->appends($request->query())
        );
    }
}
