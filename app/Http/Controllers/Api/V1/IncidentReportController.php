<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\Incident\IncidentReportDecisionPosted;
use App\Events\Incident\IncidentReportResponseSubmitted;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AdmitIncidentReportRequest;
use App\Http\Requests\Api\V1\AppealIncidentReportRequest;
use App\Http\Requests\Api\V1\IndexIncidentReportCommentsRequest;
use App\Http\Requests\Api\V1\IndexIncidentReportsRequest;
use App\Http\Requests\Api\V1\ResolveIncidentReportRequest;
use App\Http\Resources\Api\V1\IncidentReportCommentResource;
use App\Http\Resources\Api\V1\IncidentReportResource;
use App\Models\IncidentReport;
use App\Models\IncidentReportComment;
use App\Services\Incident\IncidentReportResolutionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class IncidentReportController extends Controller
{
    public function __construct(
        private readonly IncidentReportResolutionService $resolutionService
    )
    {
    }

    public function index(IndexIncidentReportsRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $query = IncidentReport::query()
            ->select('incident_reports.*')
            ->with(['reporterUser', 'reportedUser', 'resolvedByUser'])
            ->selectSub(function ($sub): void {
                $sub->from('incident_reports as strike_reports')
                    ->selectRaw('count(*)')
                    ->whereColumn('strike_reports.reported_user_id', 'incident_reports.reported_user_id')
                    ->where('strike_reports.source_type', 'battle')
                    ->where('strike_reports.status', 'resolved');
            }, 'reported_user_strike_count');

        if (! $this->isStaff($user)) {
            $query->where(function ($builder) use ($user): void {
                $builder->where('reporter_user_id', $user->id)
                    ->orWhere('reported_user_id', $user->id)
                    ->orWhere('resolved_by_user_id', $user->id);
            });
        }

        $filters = $request->validated();

        foreach ([
            'status',
            'severity',
            'source_type',
            'source_id',
            'reporter_user_id',
            'reported_user_id',
        ] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }

        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 100));

        $reports = $query
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($perPage)
            ->appends($request->query());

        return IncidentReportResource::collection($reports);
    }

    public function show(Request $request, IncidentReport $report): IncidentReportResource
    {
        $user = $this->ensureCanViewReport($request, $report);
        $report->setAttribute('reported_user_strike_count', $this->resolveStrikeCount($report));

        if ($this->isStaff($user)) {
            $report->load(['reporterUser', 'reportedUser', 'resolvedByUser']);
        } else {
            $report->load(['reporterUser', 'reportedUser', 'resolvedByUser']);
        }

        return new IncidentReportResource($report);
    }

    public function comments(
        IndexIncidentReportCommentsRequest $request,
        IncidentReport $report
    ): AnonymousResourceCollection {
        $this->ensureCanViewReport($request, $report);

        $filters = $request->validated();

        $query = IncidentReportComment::query()
            ->where('report_id', $report->id)
            ->with('authorUser');

        if (array_key_exists('is_internal', $filters)) {
            $query->where('is_internal', (bool) $filters['is_internal']);
        }

        $comments = $query
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->appends($request->query());

        return IncidentReportCommentResource::collection($comments);
    }

    public function appeal(
        AppealIncidentReportRequest $request,
        IncidentReport $report
    ): IncidentReportResource {
        $user = $this->ensureCanViewReport($request, $report);

        abort_if((int) ($report->reported_user_id ?? 0) !== (int) $user->id, Response::HTTP_FORBIDDEN);

        if (! in_array($report->status, ['open', 'under_review'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only open or under-review reports can be appealed.'],
            ]);
        }

        IncidentReportComment::query()->create([
            'report_id' => (int) $report->id,
            'author_user_id' => (int) $user->id,
            'comment' => (string) $request->validated('message'),
            'is_internal' => false,
        ]);

        if ($report->status === 'open') {
            $report->status = 'under_review';
            $report->save();
        }
        IncidentReportResponseSubmitted::dispatch(
            (int) $report->id,
            (int) $user->id,
            'appeal'
        );

        $report->setAttribute('reported_user_strike_count', $this->resolveStrikeCount($report));
        $report->load(['reporterUser', 'reportedUser', 'resolvedByUser']);

        return new IncidentReportResource($report);
    }

    public function admit(
        AdmitIncidentReportRequest $request,
        IncidentReport $report
    ): IncidentReportResource {
        $user = $this->ensureCanViewReport($request, $report);

        abort_if((int) ($report->reported_user_id ?? 0) !== (int) $user->id, Response::HTTP_FORBIDDEN);

        if (! in_array($report->status, ['open', 'under_review'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only open or under-review reports can be admitted.'],
            ]);
        }

        $admitMessage = trim((string) $request->validated('message', ''));

        // Create the player's concede comment first so it appears before the
        // internal resolution comment that resolve() appends.
        IncidentReportComment::query()->create([
            'report_id' => (int) $report->id,
            'author_user_id' => (int) $user->id,
            'comment' => $admitMessage !== ''
                ? $admitMessage
                : 'I admit this report and accept moderator review.',
            'is_internal' => false,
        ]);

        // Close the report immediately so ensureUserIsNotReportBlocked no
        // longer treats it as an active (open / under_review) report.
        $resolvedReport = $this->resolutionService->resolve(
            $report,
            $user,
            'closed',
            'Player conceded: ' . ($admitMessage !== '' ? $admitMessage : 'I admit this report and accept moderator review.'),
            null // no penalty on self-concede
        );

        IncidentReportResponseSubmitted::dispatch(
            (int) $resolvedReport->id,
            (int) $user->id,
            'admit'
        );
        $resolvedReport->setAttribute('reported_user_strike_count', $this->resolveStrikeCount($resolvedReport));

        return new IncidentReportResource($resolvedReport);
    }

    public function decision(
        ResolveIncidentReportRequest $request,
        IncidentReport $report
    ): IncidentReportResource {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        abort_if(! $this->isStaff($user), Response::HTTP_FORBIDDEN);

        $validated = $request->validated();
        if (array_key_exists('severity', $validated)) {
            $report->severity = (string) $validated['severity'];
            $report->save();
        }

        $penaltyTarget = (string) ($validated['penalty_target'] ?? 'reported_player');
        $isReporterTarget = $penaltyTarget === 'reporter';

        $penaltyPoints = $isReporterTarget
            ? null
            : (array_key_exists('penalty_points', $validated) ? (float) $validated['penalty_points'] : null);

        $reporterPenaltyPoints = $isReporterTarget
            ? (array_key_exists('reporter_penalty_points', $validated) ? (float) $validated['reporter_penalty_points'] : null)
            : null;

        $resolved = $this->resolutionService->resolve(
            report: $report,
            resolver: $user,
            decision: (string) $validated['decision'],
            note: (string) $validated['decision_note'],
            penaltyPoints: $penaltyPoints,
            reporterPenaltyPoints: $reporterPenaltyPoints
        );
        IncidentReportDecisionPosted::dispatch(
            (int) $resolved->id,
            (int) $user->id,
            (string) $validated['decision'],
            $penaltyPoints,
            $reporterPenaltyPoints
        );

        $resolved->setAttribute('reported_user_strike_count', $this->resolveStrikeCount($resolved));

        return new IncidentReportResource($resolved);
    }

    private function ensureCanViewReport(Request $request, IncidentReport $report): \App\Models\User
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        if ($this->isStaff($user)) {
            return $user;
        }

        $canView = (int) $report->reporter_user_id === (int) $user->id
            || (int) ($report->reported_user_id ?? 0) === (int) $user->id
            || (int) ($report->resolved_by_user_id ?? 0) === (int) $user->id;

        abort_if(! $canView, Response::HTTP_FORBIDDEN);

        return $user;
    }

    private function isStaff(\App\Models\User $user): bool
    {
        return $user->hasAnyRole(['admin', 'moderator']);
    }

    private function resolveStrikeCount(IncidentReport $report): int
    {
        $reportedUserId = (int) ($report->reported_user_id ?? 0);
        if ($reportedUserId <= 0) {
            return 0;
        }

        return (int) IncidentReport::query()
            ->where('reported_user_id', $reportedUserId)
            ->where('source_type', 'battle')
            ->where('status', 'resolved')
            ->count();
    }
}
