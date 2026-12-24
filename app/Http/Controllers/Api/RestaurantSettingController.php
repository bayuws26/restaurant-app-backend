<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Models\RestaurantSetting;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class RestaurantSettingController extends Controller
{
    /**
     * Ambil pengaturan restoran (Bisa diakses publik agar halaman Login & Navbar bisa menampilkan nama/logo)
     */
    public function show()
    {
        $setting = Cache::remember('restaurant_setting', 3600, function () {
            return RestaurantSetting::firstOrCreate(
                ['id' => 1],
                [
                    'restaurant_name' => 'Restoran Nusantara',
                    'tagline' => 'Cita Rasa Asli Indonesia',
                    'address' => 'Jl. Merdeka No. 123, Jakarta',
                    'phone' => '021-5551234',
                    'receipt_footer' => 'Terima kasih atas kunjungan Anda!',
                ]
            );
        });
        
        // $setting = RestaurantSetting::firstOrCreate(
        //     ['id' => 1],
        //     [
        //         'restaurant_name' => 'Restoran Nusantara',
        //         'tagline' => 'Cita Rasa Asli Indonesia',
        //         'address' => 'Jl. Merdeka No. 123, Jakarta',
        //         'phone' => '021-5551234',
        //         'receipt_footer' => 'Terima kasih atas kunjungan Anda! Selamat menikmati.',
        //     ]
        // );

        return response()->json([
            'status' => 'success',
            'data' => $setting,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Update pengaturan & upload logo restoran (Khusus Manager)
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'restaurant_name' => 'required|string|max:150',
            'tagline' => 'nullable|string|max:200',
            'address' => 'nullable|string|max:500',
            'phone' => 'nullable|string|max:50',
            'receipt_footer' => 'nullable|string|max:255',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,webp,svg|max:2048',
        ]);

        $setting = RestaurantSetting::firstOrCreate(['id' => 1]);

        if ($request->hasFile('logo')) {
            // Hapus file logo lama jika ada
            if ($setting->logo_path && Storage::disk('public')->exists($setting->logo_path)) {
                Storage::disk('public')->delete($setting->logo_path);
            }

            $path = $request->file('logo')->store('logos', 'public');
            $setting->logo_path = $path;
        }

        $setting->restaurant_name = $validated['restaurant_name'];
        $setting->tagline = $validated['tagline'] ?? null;
        $setting->address = $validated['address'] ?? null;
        $setting->phone = $validated['phone'] ?? null;
        $setting->receipt_footer = $validated['receipt_footer'] ?? null;
        $setting->save();

        Cache::forget('restaurant_setting');
        
        return response()->json([
            'status' => 'success',
            'message' => 'Pengaturan profil restoran berhasil diperbarui.',
            'data' => $setting->fresh(),
        ]);
    }
}