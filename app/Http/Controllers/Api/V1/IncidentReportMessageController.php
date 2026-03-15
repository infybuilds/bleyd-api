<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexIncidentReportMessagesRequest;
use App\Http\Requests\Api\V1\StoreIncidentReportMessageRequest;
use App\Http\Resources\Api\V1\IncidentReportMessageResource;
use App\Models\IncidentReport;
use App\Models\IncidentReportMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class IncidentReportMessageController extends Controller
{
    public function index(
        IndexIncidentReportMessagesRequest $request,
        IncidentReport $report
    ): AnonymousResourceCollection {
        $this->ensureParticipant($request->user(), $report);

        $validated = $request->validated();
        $perPage = max(1, min((int) ($validated['per_page'] ?? 20), 100));

        $messages = IncidentReportMessage::where('incident_report_id', $report->id)
            ->with('user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->appends($request->query());

        return IncidentReportMessageResource::collection($messages);
    }

    public function store(
        StoreIncidentReportMessageRequest $request,
        IncidentReport $report
    ): JsonResponse {
        $this->ensureParticipant($request->user(), $report);

        if (! in_array($report->status, ['open', 'under_review'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Cannot send messages on a resolved report.'],
            ]);
        }

        $validated = $request->validated();

        $msg = IncidentReportMessage::create([
            'incident_report_id' => $report->id,
            'user_id' => $request->user()->id,
            'message' => $validated['message'],
        ]);

        $msg->load('user');

        return (new IncidentReportMessageResource($msg))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    private function ensureParticipant(User $user, IncidentReport $report): void
    {
        if ($user->hasAnyRole(['admin', 'moderator'])) {
            return;
        }

        $isParticipant = (int) $report->reporter_user_id === (int) $user->id
            || (int) ($report->reported_user_id ?? 0) === (int) $user->id
            || (int) ($report->resolved_by_user_id ?? 0) === (int) $user->id;

        abort_if(! $isParticipant, 403);
    }
}
