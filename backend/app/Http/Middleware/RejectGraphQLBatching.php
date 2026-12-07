<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects JSON-array GraphQL HTTP batch payloads before execution.
 *
 * The Nuxt/urql client sends single operations only; disallowing HTTP batching
 * prevents multiplying query/mutation cost and bypassing per-request limits
 * with a single HTTP request.
 */
final class RejectGraphQLBatching
{
    public function handle(Request $request, Closure $next): Response
    {
        $content = $request->getContent();
        if ($content !== '') {
            $decoded = json_decode($content, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                return $this->reject();
            }
        }

        // Multipart GraphQL uploads carry the payload in the `operations` field.
        $operations = $request->input('operations');
        if (is_string($operations) && $operations !== '') {
            $decodedOperations = json_decode($operations, true);
            if (is_array($decodedOperations) && array_is_list($decodedOperations)) {
                return $this->reject();
            }
        }

        return $next($request);
    }

    private function reject(): JsonResponse
    {
        return new JsonResponse([
            'errors' => [
                [
                    'message' => 'Batched GraphQL requests are not supported.',
                    'extensions' => ['code' => 'BATCHING_NOT_SUPPORTED'],
                ],
            ],
        ], 400);
    }
}
