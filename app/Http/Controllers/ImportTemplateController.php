<?php

namespace App\Http\Controllers;

use App\Services\Import\ImportService;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ImportTemplateController extends Controller
{
    public function __invoke(string $type, ImportService $service): BinaryFileResponse
    {
        abort_unless(in_array($type, ImportService::TYPES, true), 404);
        abort_unless(Gate::allows('imports.run'), 403);

        $path = tempnam(sys_get_temp_dir(), 'qsl').'.xlsx';
        $service->writeTemplate($type, $path);

        return response()->download($path, "qsl-template-{$type}.xlsx")->deleteFileAfterSend();
    }
}
