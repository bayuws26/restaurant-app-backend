<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    /**
     * Memeriksa apakah user yang terautentikasi memiliki salah satu role yang diizinkan.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        // 1. Pastikan user terautentikasi
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated. Silakan login terlebih dahulu.'
            ], 401);
        }

        // 2. Pastikan akun masih aktif (antisipasi akun dinonaktifkan saat sedang login)
        if (!$user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun Anda berstatus nonaktif.'
            ], 403);
        }

        // 3. Cek apakah role user termasuk dalam daftar $roles yang diizinkan
        if (!in_array($user->role, $roles)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akses ditolak. Fitur ini hanya untuk role: ' . implode(', ', $roles) . '.'
            ], 403);
        }

        return $next($request);
    }
}