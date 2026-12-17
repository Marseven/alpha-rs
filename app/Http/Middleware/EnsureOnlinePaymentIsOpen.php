<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While PVit runs on its lab account (PVIT_LAB=true), a simulated "success"
 * would credit a real quote or folder without any money received. Only a
 * back-office admin may then start a charge, to run the lab tests; anyone
 * else is turned away before PVit is called, so no payment row is created.
 */
final class EnsureOnlinePaymentIsOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('services.pvit.lab') && ! $request->user()?->isPlatformAdmin()) {
            return back()->with('error', 'Le paiement en ligne est momentanément indisponible.');
        }

        return $next($request);
    }
}
