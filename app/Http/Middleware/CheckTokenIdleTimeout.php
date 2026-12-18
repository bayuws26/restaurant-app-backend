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

            // Cek jika tidak ada aktivitas selama 2 jam (120 menit)
            if ($lastActivity && $lastActivity->diffInMinutes(now()) >= 120) {
                $token->delete();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Sesi Anda telah berakhir karena tidak ada aktivitas selama 2 jam. Silakan login kembali.'
                ], 401);
            }
        }

        return $next($request);
    }
}