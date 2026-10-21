<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Honours the "Idempotency-Key" header on write requests: a retried request
 * with the same key and body gets the stored response instead of being
 * executed twice; the same key with a different body is rejected.
 */
class EnsureIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        if ($key === null || $request->isMethodSafe()) {
            return $next($request);
        }

        if (strlen($key) > 120 || ! preg_match('/^[A-Za-z0-9._:\-]+$/', $key)) {
            return response()->json(['error' => ['code' => 'invalid_idempotency_key', 'message' => 'Idempotency-Key must be 1-120 chars of [A-Za-z0-9._:-].']], 400);
        }

        $clientId = $request->attributes->get('api_client_id');
        $hash = hash('sha256', $request->method().' '.$request->path().' '.$request->getContent());

        $existing = IdempotencyKey::query()->where('api_client_id', $clientId)->where('key', $key)->first();
        if ($existing) {
            return $this->replay($existing, $hash);
        }

        try {
            $record = IdempotencyKey::query()->create([
                'api_client_id' => $clientId,
                'key' => $key,
                'method' => $request->method(),
                'path' => substr($request->path(), 0, 255),
                'request_hash' => $hash,
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = IdempotencyKey::query()->where('api_client_id', $clientId)->where('key', $key)->first();

            return $existing ? $this->replay($existing, $hash) : response()->json(['error' => ['code' => 'conflict']], 409);
        }

        $response = $next($request);

        if ($response->getStatusCode() >= 500) {
            $record->delete(); // let the client retry a server error

            return $response;
        }

        $record->update(['response_status' => $response->getStatusCode(), 'response_body' => $response->getContent()]);
        $response->headers->set('Idempotency-Key', $key);

        return $response;
    }

    private function replay(IdempotencyKey $existing, string $hash): Response
    {
        if (! hash_equals($existing->request_hash, $hash)) {
            return response()->json(['error' => ['code' => 'idempotency_key_reused', 'message' => 'This Idempotency-Key was used with a different request.']], 422);
        }

        if ($existing->response_status === null) {
            return response()->json(['error' => ['code' => 'request_in_progress', 'message' => 'The original request is still being processed.']], 409);
        }

        return response($existing->response_body, $existing->response_status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
