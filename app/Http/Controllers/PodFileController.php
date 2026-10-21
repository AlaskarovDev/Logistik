<?php

namespace App\Http\Controllers;

use App\Models\ProofOfDelivery;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves signature / photo files of a proof of delivery to authorised users only. */
class PodFileController extends Controller
{
    public function __invoke(ProofOfDelivery $pod, string $kind, int $index = 0): StreamedResponse
    {
        abort_unless(Gate::allows('orders.view') || Gate::allows('trips.view'), 403);

        $path = match ($kind) {
            'signature' => $pod->signature_path,
            'photo' => $pod->photo_paths[$index] ?? null,
            default => null,
        };
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
