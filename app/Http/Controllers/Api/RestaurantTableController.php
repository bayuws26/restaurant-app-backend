<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RestaurantTable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class RestaurantTableController extends Controller
{
    /**
     * Menampilkan semua meja beserta filter status (available / occupied)
     */
    public function index(Request $request)
    {
        $query = RestaurantTable::query();

        $query->when($request->status, function ($q, $status) {
            $q->where('status', $status);
        });

        $tables = $query->orderBy('table_number')->get();

        return response()->json([
            'status' => 'success',
            'data' => $tables
        ]);
    }

    /**
     * Menambah meja baru (Khusus Manager)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'table_number' => 'required|string|max:20|unique:tables,table_number',
            'capacity' => 'required|integer|min:1|max:50',
        ]);

        $table = RestaurantTable::create([
            'table_number' => strtoupper($validated['table_number']),
            'capacity' => $validated['capacity'],
            'status' => 'available',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Meja berhasil ditambahkan.',
            'data' => $table
        ], 201);
    }

    /**
     * Mengubah data meja (Khusus Manager)
     */
    public function update(Request $request, RestaurantTable $table)
    {
        $validated = $request->validate([
            'table_number' => 'required|string|max:20|unique:tables,table_number,' . $table->id,
            'capacity' => 'required|integer|min:1|max:50',
            'status' => 'sometimes|in:available,occupied',
        ]);

        $validated['table_number'] = strtoupper($validated['table_number']);
        $table->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Data meja berhasil diperbarui.',
            'data' => $table
        ]);
    }

    /**
     * Menghapus meja (Khusus Manager)
     */
    public function destroy(RestaurantTable $table)
    {
        if ($table->status === 'occupied') {
            return response()->json([
                'status' => 'error',
                'message' => 'Meja sedang terisi pelanggan dan tidak dapat dihapus.'
            ], 400);
        }

        try {
            $table->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Meja berhasil dihapus.'
            ]);
        } catch (QueryException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Meja tidak dapat dihapus karena memiliki riwayat transaksi.'
            ], 409);
        }
    }
}