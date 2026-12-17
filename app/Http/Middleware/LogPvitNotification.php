<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Requests\PvitNotificationRequest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Access log of the PVit webhook, since Hostinger keeps no HTTP access log:
 * one line on entry, before the payload is checked, and one with the HTTP
 * status sent back. Only whitelisted fields are logged, bounded: never the URL
 * token, the payer (customerID) nor the raw body.
 *
 * Anyone can call the URL: without the right token, a single line with no
 * field chosen by the caller, at most 5 a minute per IP, so the log cannot be
 * flooded (the request then answers 404).
 */
final class LogPvitNotification
{
    private const REJECTED_LINES_PER_MINUTE = 5;

    public function handle(Request $request, Closure $next): Response
    {
        if (! PvitNotificationRequest::hasValidToken($request)) {
            RateLimiter::attempt(
                'pvit-webhook-log:' . $request->ip(),
                self::REJECTED_LINES_PER_MINUTE,
                fn () => Log::warning('PVit webhook rejected: wrong token'),
            );

            return $next($request);
        }

        $context = [
            'merchant_reference_id' => $this->field($request, 'merchantReferenceId'),
            'transaction_id' => $this->field($request, 'transactionId'),
            'status' => $this->field($request, 'status'),
            'code' => $this->field($request, 'code'),
            'content_type' => Str::limit((string) $request->header('Content-Type'), 100),
        ];
        Log::info('PVit webhook received', $context);

        $response = $next($request);

        $status = $response->getStatusCode();
        Log::log($status === 200 ? 'info' : 'warning', 'PVit webhook answered', $context + ['http_status' => $status]);

        return $response;
    }

    /** Untrusted input: scalars only, at most 64 characters. */
    private function field(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_scalar($value) ? Str::limit((string) $value, 64) : null;
    }
}
