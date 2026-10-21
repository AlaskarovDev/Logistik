<?php

namespace App\Http\Controllers;

use App\Models\VehicleDocument;
use App\Models\VehicleInspection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves private fleet files (vehicle documents, inspection photos) to authorised users. */
class FleetFileController extends Controller
{
    public function document(VehicleDocument $document): StreamedResponse
    {
        abort_unless(Gate::allows('fleet.view'), 403);

        return $this->stream($document->file_path);
    }

    public function inspectionPhoto(VehicleInspection $inspection, int $index): StreamedResponse
    {
        abort_unless(Gate::allows('inspections.view'), 403);

        return $this->stream($inspection->photo_paths[$index] ?? null);
    }

    private function stream(?string $path): StreamedResponse
    {
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
