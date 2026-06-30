<?php

declare(strict_types=1);

namespace MizanCore\BaasLaravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use MizanCore\BaasSdk\Webhook\MizanWebhooks;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verify the X-Webhook-Signature header on inbound MizanCore BaaS webhooks.
 *
 * Reads the RAW request body ($request->getContent()) — NOT the parsed/
 * re-serialized payload — because the signature is computed over the backend's
 * exact canonicalization (see MizanWebhooks). Aborts 401 (timing-safe) on
 * mismatch.
 */
final class VerifyMizanWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('mizancore-baas.webhook_secret', '');
        $signature = (string) $request->header('X-Webhook-Signature', '');
        $rawBody = $request->getContent();

        if (!MizanWebhooks::verify($rawBody, $signature, $secret)) {
            abort(401, 'Invalid webhook signature.');
        }

        return $next($request);
    }
}
