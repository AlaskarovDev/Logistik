<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\IntegrationLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

abstract class ApiController extends Controller
{
    protected function client(Request $request): ApiClient
    {
        return $request->attributes->get('api_client');
    }

    /** The "source" stamped on records: explicit header, else the key's default. */
    protected function source(Request $request): string
    {
        $source = (string) ($request->header('X-Source') ?: $this->client($request)->default_source);

        return preg_match('/^[a-z0-9_\-]{1,40}$/', $source) ? $source : 'erp';
    }

    /**
     * Runs $handler for every element of "items", validating each one on its
     * own. Returns per-item results so the ERP can retry only the failures.
     *
     * @param  Closure(array): array{0: \Illuminate\Database\Eloquent\Model, 1: bool}  $handler
     */
    protected function batch(Request $request, array $rules, string $entity, Closure $handler): JsonResponse
    {
        $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.config('integrations.max_batch')],
        ]);

        $results = [];
        $summary = ['created' => 0, 'updated' => 0, 'failed' => 0];

        foreach ($request->input('items') as $index => $item) {
            try {
                $data = Validator::make(is_array($item) ? $item : [], $rules)->validate();
                [$model, $created] = $handler($data);
                $summary[$created ? 'created' : 'updated']++;
                $results[] = ['index' => $index, 'status' => $created ? 'created' : 'updated', 'id' => $model->getKey(), 'external_id' => $data['external_id'] ?? null];
            } catch (ValidationException $e) {
                $summary['failed']++;
                $results[] = ['index' => $index, 'status' => 'error', 'external_id' => $item['external_id'] ?? null, 'errors' => $e->errors()];
            } catch (Throwable $e) {
                report($e);
                $summary['failed']++;
                $results[] = ['index' => $index, 'status' => 'error', 'external_id' => $item['external_id'] ?? null, 'errors' => ['_' => [$this->safeMessage($e)]]];
            }
        }

        $this->log($request, "{$entity}.batch", $entity, null, $summary['failed'] ? 'error' : 'ok', 200,
            "created={$summary['created']} updated={$summary['updated']} failed={$summary['failed']}");

        return response()->json(['summary' => $summary, 'results' => $results]);
    }

    protected function log(Request $request, string $action, ?string $entity, ?string $externalId, string $status, ?int $http, ?string $message = null, ?array $payload = null): void
    {
        IntegrationLog::record([
            'api_client_id' => $request->attributes->get('api_client_id'),
            'direction' => 'inbound',
            'channel' => 'api',
            'action' => $action,
            'entity' => $entity,
            'external_id' => $externalId,
            'status' => $status,
            'http_status' => $http,
            'duration_ms' => (int) ((microtime(true) - (float) $request->server('REQUEST_TIME_FLOAT', microtime(true))) * 1000),
            'message' => $message,
            'payload' => $payload,
        ]);
    }

    protected function safeMessage(Throwable $e): string
    {
        return $e instanceof \RuntimeException && ! $e instanceof \PDOException
            ? $e->getMessage()
            : __('Daxili xəta. Dəstək xidmətinə müraciət edin.');
    }
}
