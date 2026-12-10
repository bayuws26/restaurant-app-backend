<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\RestaurantTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    /**
     * Menampilkan daftar pesanan (mendukung filter status & pencarian nomor transaksi/meja)
     */
    public function index(Request $request)
    {
        $query = Order::with([
            'table:id,table_number',
            'waiter:id,name',
            'items.menu:id,name',
            'payment:id,order_id,payment_method,paid_at',
        ]);

        // Filter berdasarkan status (misal: ?status=ordered atau ?status=active)
        if ($request->status === 'active') {
            $query->whereIn('status', ['ordered', 'prepared']);
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter rentang tanggal (untuk laporan Manager)
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }
        
        // Pencarian nomor transaksi atau nama pelanggan
        $query->when($request->search, function ($q, $search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('transaction_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%");
            });
        });

        $orders = $query->latest()->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    /**
     * Detail lengkap 1 pesanan beserta riwayat status & pembayaran
     */
    public function show(Order $order)
    {
        $order->load([
            'table:id,table_number,capacity',
            'waiter:id,name',
            'canceller:id,name',
            'items.menu:id,name',
            'statusHistories.changer:id,name',
            'payment.cashier:id,name',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $order,
        ]);
    }

    /**
     * Membuat pesanan baru (Khusus Waitress & Manager)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'table_id' => 'required|exists:tables,id',
            'customer_name' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.menu_id' => 'required|exists:menus,id',
            'items.*.quantity' => 'required|integer|min:1|max:100',
            'items.*.notes' => 'nullable|string|max:255',
        ]);

        try {
            $order = DB::transaction(function () use ($validated, $request) {
                // 1. Kunci baris meja agar tidak dibooking dua waitress bersamaan
                $table = RestaurantTable::lockForUpdate()->findOrFail($validated['table_id']);

                if ($table->status !== 'available') {
                    throw new \Exception("Meja {$table->table_number} sedang terisi pelanggan lain.");
                }

                // 2. Generate nomor transaksi otomatis: TRX-YYYYMMDD-XXXX
                $today = now()->format('Ymd');
                $todayCount = Order::whereDate('created_at', today())->lockForUpdate()->count() + 1;
                $transactionNumber = 'TRX-' . $today . '-' . str_pad($todayCount, 4, '0', STR_PAD_LEFT);

                // 3. Buat header pesanan
                $order = Order::create([
                    'transaction_number' => $transactionNumber,
                    'table_id' => $table->id,
                    'user_id' => $request->user()->id,
                    'customer_name' => $validated['customer_name'] ?? 'Pelanggan Meja ' . $table->table_number,
                    'status' => 'ordered',
                    'total_amount' => 0,
                    'notes' => $validated['notes'] ?? null,
                ]);

                // 4. Simpan item menu dengan snapshot harga asli dari database
                $totalAmount = 0;

                foreach ($validated['items'] as $itemData) {
                    $menu = Menu::findOrFail($itemData['menu_id']);

                    if (!$menu->is_available) {
                        throw new \Exception("Menu '{$menu->name}' sedang habis dan tidak dapat dipesan.");
                    }

                    $subtotal = $menu->price * $itemData['quantity'];
                    $totalAmount += $subtotal;

                    OrderItem::create([
                        'order_id' => $order->id,
                        'menu_id' => $menu->id,
                        'quantity' => $itemData['quantity'],
                        'unit_price' => $menu->price, // Snapshot harga saat dipesan
                        'subtotal' => $subtotal,
                        'notes' => $itemData['notes'] ?? null,
                        'status' => 'active',
                    ]);
                }

                // 5. Perbarui total tagihan & ubah status meja menjadi occupied
                $order->update(['total_amount' => $totalAmount]);
                $table->update(['status' => 'occupied']);

                // 6. Catat riwayat status awal
                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'changed_by' => $request->user()->id,
                    'status' => 'ordered',
                    'notes' => 'Pesanan dibuat untuk meja ' . $table->table_number,
                ]);

                return $order->load(['table:id,table_number', 'items.menu:id,name']);
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Pesanan berhasil dibuat dan diteruskan ke dapur.',
                'data' => $order,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Fitur Pindah Meja (Waitress & Manager)
     */
    public function transferTable(Request $request, Order $order)
    {
        $validated = $request->validate([
            'new_table_id' => 'required|exists:tables,id|different:table_id',
        ]);

        if (in_array($order->status, ['paid', 'cancelled'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan yang sudah selesai atau dibatalkan tidak dapat pindah meja.',
            ], 400);
        }

        try {
            DB::transaction(function () use ($order, $validated, $request) {
                $oldTable = RestaurantTable::lockForUpdate()->findOrFail($order->table_id);
                $newTable = RestaurantTable::lockForUpdate()->findOrFail($validated['new_table_id']);

                if ($newTable->status !== 'available') {
                    throw new \Exception("Meja tujuan {$newTable->table_number} sedang terisi.");
                }

                $oldTable->update(['status' => 'available']);
                $newTable->update(['status' => 'occupied']);
                $order->update(['table_id' => $newTable->id]);

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'changed_by' => $request->user()->id,
                    'status' => $order->status,
                    'notes' => "Pindah dari meja {$oldTable->table_number} ke meja {$newTable->table_number}",
                ]);
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Berhasil memindahkan meja pesanan.',
                'data' => $order->fresh(['table:id,table_number']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Pembatalan Pesanan (Waitress hanya boleh saat status 'ordered', Manager boleh saat 'ordered' atau 'prepared')
     */
    public function cancel(Request $request, Order $order)
    {
        $validated = $request->validate([
            'cancel_reason' => 'required|string|min:3|max:255',
        ]);

        $user = $request->user();

        if ($order->status === 'paid' || $order->status === 'cancelled') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan sudah dibayar atau sudah dibatalkan sebelumnya.',
            ], 400);
        }

        if ($order->status === 'prepared' && $user->role !== 'manager') {
            return response()->json([
                'status' => 'error',
                'message' => 'Makanan sudah selesai dimasak. Pembatalan memerlukan otorisasi Manager.',
            ], 403);
        }

        DB::transaction(function () use ($order, $validated, $user) {
            $order->update([
                'status' => 'cancelled',
                'cancel_reason' => $validated['cancel_reason'],
                'cancelled_by' => $user->id,
            ]);

            // Kembalikan status meja menjadi available
            if ($order->table) {
                $order->table->update(['status' => 'available']);
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $user->id,
                'status' => 'cancelled',
                'notes' => 'Pesanan dibatalkan: ' . $validated['cancel_reason'],
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Pesanan berhasil dibatalkan dan meja kembali tersedia.',
        ]);
    }

    /**
     * Chef menandai makanan telah selesai disiapkan (ordered -> prepared)
     */
    public function markAsPrepared(Request $request, Order $order)
    {
        if ($order->status !== 'ordered') {
            return response()->json([
                'status' => 'error',
                'message' => "Pesanan tidak dapat diproses karena berstatus '{$order->status}'. Hanya pesanan berstatus 'ordered' yang dapat disiapkan.",
            ], 400);
        }

        // Pastikan masih ada item aktif (bukan seluruhnya di-void)
        $activeItemsCount = $order->items()->where('status', 'active')->count();
        if ($activeItemsCount === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada item menu aktif pada pesanan ini.',
            ], 400);
        }

        DB::transaction(function () use ($order, $request) {
            $order->update([
                'status' => 'prepared',
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $request->user()->id,
                'status' => 'prepared',
                'notes' => 'Makanan selesai disiapkan oleh dapur (Chef: ' . $request->user()->name . ')',
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => "Pesanan meja {$order->table?->table_number} selesai dimasak dan siap disajikan.",
            'data' => $order->fresh(['table:id,table_number', 'items.menu:id,name']),
        ]);
    }
}