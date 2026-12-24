<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckTokenIdleTimeout
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->currentAccessToken()) {
            $token = $user->currentAccessToken();

            $lastActivity = $token->last_used_at ?? $token->created_at;

            // 1. Batas idle 2 jam (120 menit) — urutan benar: lampau -> sekarang (hasil positif)
            if ($lastActivity && $lastActivity->diffInMinutes(now()) >= 120) {
                $token->delete();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Sesi Anda telah berakhir karena tidak ada aktivitas selama 2 jam. Silakan login kembali.',
                ], 401);
            }

            // 2. Perbarui last_used_at maksimal sekali setiap 10 menit
            if (
                !$token->last_used_at ||
                $token->last_used_at->diffInMinutes(now()) >= 10
            ) {
                $token->allowLastUsedUpdate = true;
                $token->forceFill([
                    'last_used_at' => now(),
                ])->save();
                $token->allowLastUsedUpdate = false;
            }
        }

        return $next($request);
    }
}