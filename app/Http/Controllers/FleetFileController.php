<?php

namespace App\Http\Controllers;

use App\Models\VehicleDocument;
use App\Models\VehicleInspection;
use App\Models\VehicleModel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves private fleet files (vehicle documents, inspection photos, vehicle model photos) to authorised users. */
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

    /** Vehicle model photo: shown on the load plan, so trip viewers may see it too. */
    public function vehicleModelPhoto(VehicleModel $vehicleModel): StreamedResponse
    {
        abort_unless(Gate::any(['vehicles.view', 'trips.view']), 403);

        return $this->stream($vehicleModel->photo_path);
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
