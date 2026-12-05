<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One error shape for the API: every JSON error (status >= 400) carries "message",
 * the text the frontend shows (getApiErrorMessage reads message first).
 *
 * Older endpoints answer {"error": "..."} only; their text is copied to "message".
 * "error" is kept because some pages still read it. Nothing else in the body changes.
 */
class EnsureErrorMessage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data) || ! is_string($data['error'] ?? null)) {
            return $response;
        }
        $message = $data['message'] ?? null;
        if (is_string($message) && trim($message) !== '') {
            return $response;
        }

        $data['message'] = $data['error'];

        return $response->setData($data);
    }
}
