<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ParentRequest;
use App\Models\TournamentRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RequestImageController extends Controller
{
    public function show(Request $request, string $type, int $requestId, string $field): StreamedResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(
            ! $actor->hasAnyRole(['admin', 'moderator']),
            Response::HTTP_FORBIDDEN,
            'Only admins or moderators can view request images.'
        );

        $requestRecord = match ($type) {
            'parent' => ParentRequest::query()->findOrFail($requestId),
            'organizer' => TournamentRequest::query()->findOrFail($requestId),
            default => abort(Response::HTTP_NOT_FOUND),
        };

        if (! in_array($field, ['id_front_image', 'id_back_image'], true)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $path = $requestRecord->{$field};
        if (! is_string($path) || trim($path) === '') {
            abort(Response::HTTP_NOT_FOUND, 'Image not found.');
        }

        abort_unless(Storage::disk('local')->exists($path), Response::HTTP_NOT_FOUND, 'Image not found.');

        return Storage::disk('local')->response($path);
    }
}
