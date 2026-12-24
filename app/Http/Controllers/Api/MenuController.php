<?php

namespace App\Http\Controllers\Api;

use App\Models\Menu;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\QueryException;

class MenuController extends Controller
{
    /**
     * Menampilkan daftar menu dengan filter pencarian, kategori, status, dan pagination
     */
    public function index(Request $request)
    {
        if ($request->boolean('all') && $request->is_available == 1) {
            $menus = Cache::remember('menus_available_all', 3600, function () {
                return Menu::with('category:id,name')
                    ->where('is_available', true)
                    ->orderBy('name')
                    ->get();
            });
        
            return response()->json([
                'status' => 'success',
                'data' => $menus,
            ]);
        }
        
        $query = Menu::with('category:id,name');

        // Filter berdasarkan pencarian nama menu
        $query->when($request->search, function ($q, $search) {
            $q->where('name', 'like', "%{$search}%");
        });

        // Filter berdasarkan ID kategori
        $query->when($request->category_id, function ($q, $categoryId) {
            $q->where('category_id', $categoryId);
        });

        // Filter berdasarkan ketersediaan (misal: ?is_available=1 untuk Waitress)
        if ($request->has('is_available') && $request->is_available !== '') {
            $query->where('is_available', filter_var($request->is_available, FILTER_VALIDATE_BOOLEAN));
        }

        // Jika parameter ?all=true dikirim (misal untuk layar POS Waitress), ambil semua tanpa pagination
        if ($request->boolean('all')) {
            $menus = $query->orderBy('name')->get();
            return response()->json([
                'status' => 'success',
                'data' => $menus
            ]);
        }

        $perPage = $request->integer('per_page', 10);
        $menus = $query->orderBy('name')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $menus
        ]);
    }

    /**
     * Tambah menu baru (Khusus Manager)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name' => 'required|string|max:150',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'is_available' => 'boolean',
        ]);

        $menu = Menu::create($validated);

        Cache::forget('menus_available_all');
        
        return response()->json([
            'status' => 'success',
            'message' => 'Menu berhasil ditambahkan.',
            'data' => $menu->load('category:id,name')
        ], 201);
    }

    /**
     * Detail 1 menu
     */
    public function show(Menu $menu)
    {
        return response()->json([
            'status' => 'success',
            'data' => $menu->load('category:id,name')
        ]);
    }

    /**
     * Ubah data menu (Khusus Manager)
     */
    public function update(Request $request, Menu $menu)
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name' => 'required|string|max:150',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'is_available' => 'boolean',
        ]);

        $menu->update($validated);

        Cache::forget('menus_available_all');
        
        return response()->json([
            'status' => 'success',
            'message' => 'Menu berhasil diperbarui.',
            'data' => $menu->load('category:id,name')
        ]);
    }

    /**
     * Saklar cepat ubah status tersedia / habis (Khusus Manager)
     */
    public function toggleAvailability(Menu $menu)
    {
        $menu->update([
            'is_available' => !$menu->is_available
        ]);

        Cache::forget('menus_available_all');
        
        return response()->json([
            'status' => 'success',
            'message' => 'Status ketersediaan menu berhasil diubah.',
            'data' => $menu
        ]);
    }

    /**
     * Hapus menu (Khusus Manager)
     */
    public function destroy(Menu $menu)
    {
        try {
            $menu->delete();

            Cache::forget('menus_available_all');
            
            return response()->json([
                'status' => 'success',
                'message' => 'Menu berhasil dihapus.'
            ]);
        } catch (QueryException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Menu tidak dapat dihapus karena sudah pernah tercatat dalam transaksi. Silakan nonaktifkan ketersediaannya saja.'
            ], 409);
        }
    }
}