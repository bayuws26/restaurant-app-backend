<?php

namespace App\Http\Controllers\Api;

use App\Models\Category;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\QueryException;

class CategoryController extends Controller
{
    /**
     * Menampilkan semua kategori beserta jumlah menu di dalamnya
     */
    public function index()
    {
        $categories = Cache::remember('categories_all', 3600, function () {
            return Category::withCount('menus')->orderBy('name')->get();
        });

        return response()->json([
            'status' => 'success',
            'data' => $categories
        ]);
    }

    /**
     * Menambah kategori baru (Khusus Manager)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:categories,name',
            'description' => 'nullable|string|max:255',
        ]);

        $category = Category::create($validated);

        Cache::forget('categories_all');
        Cache::forget('menus_available_all'); // Nama kategori ikut menempel di relasi menu

        return response()->json([
            'status' => 'success',
            'message' => 'Kategori berhasil ditambahkan.',
            'data' => $category
        ], 201);
    }

    /**
     * Mengubah data kategori (Khusus Manager)
     */
    public function update(Request $request, Category $category)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:categories,name,' . $category->id,
            'description' => 'nullable|string|max:255',
        ]);

        $category->update($validated);

        Cache::forget('categories_all');
        Cache::forget('menus_available_all'); // Nama kategori ikut menempel di relasi menu
        
        return response()->json([
            'status' => 'success',
            'message' => 'Kategori berhasil diperbarui.',
            'data' => $category
        ]);
    }

    /**
     * Menghapus kategori (Khusus Manager)
     */
    public function destroy(Category $category)
    {
        try {
            $category->delete();

            Cache::forget('categories_all');
            Cache::forget('menus_available_all'); // Nama kategori ikut menempel di relasi menu
            
            return response()->json([
                'status' => 'success',
                'message' => 'Kategori berhasil dihapus.'
            ]);
        } catch (QueryException $e) {
            // Menangkap error jika kategori masih digunakan oleh tabel menus
            return response()->json([
                'status' => 'error',
                'message' => 'Kategori tidak dapat dihapus karena masih memiliki daftar menu.'
            ], 409);
        }
    }
}