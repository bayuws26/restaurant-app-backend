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
    public function index(Request $request)
    {
        $query = Order::with([
            'table:id,table_number',
            'waiter:id,name',
            'items.menu:id,name',
            'payment:id,order_id,payment_method,amount_paid,change_amount,refunded_amount,refund_reason,refunded_at,paid_at',
        ]);

        // 1. Layar Dapur Chef: semua pesanan aktif yang belum selesai dimasak atau masih aktif
        if ($request->boolean('kitchen_queue')) {
            $query->where('status', '!=', 'cancelled')
                ->where(function ($q) {
                    $q->whereIn('status', ['ordered', 'prepared', 'already_paid'])
                      ->orWhere('is_cooked', false);
                });
        }
        // 2. Tab Pesanan Aktif Waitress: ordered, prepared, dan already_paid
        elseif ($request->status === 'active') {
            $query->whereIn('status', ['ordered', 'prepared', 'already_paid']);
        }
        // 3. Tab Kasir "Masih Dimasak / Bayar Awal": ordered dan already_paid
        elseif ($request->status === 'early_pay') {
            $query->whereIn('status', ['ordered', 'already_paid']);
        }
        // 4. Filter status spesifik lainnya (prepared, paid, cancelled)
        elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        if ($request->boolean('has_refund')) {
            $query->whereHas('payment', function ($q) {
                $q->where('refunded_amount', '>', 0);
            });
        }

        $query->when($request->search, function ($q, $search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('transaction_number', 'ilike', "%{$search}%")
                    ->orWhere('customer_name', 'ilike', "%{$search}%");
            });
        });

        $orders = $query->latest()->paginate($request->integer('per_page', 15));

        $response = [
            'status' => 'success',
            'data' => $orders,
        ];

        if ($request->boolean('with_counts')) {
            $response['prepared_count'] = Order::where('status', 'prepared')->count();
            $response['early_pay_count'] = Order::whereIn('status', ['ordered', 'already_paid'])->count();
        }

        return response()->json($response);
    }

    public function show(Order $order)
    {
        $order->load([
            'table:id,table_number,capacity',
            'waiter:id,name',
            'canceller:id,name',
            'items.menu:id,name',
            'items.voider:id,name',
            'statusHistories.changer:id,name',
            'payment.cashier:id,name',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $order,
        ]);
    }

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
                $table = RestaurantTable::lockForUpdate()->findOrFail($validated['table_id']);

                if ($table->status !== 'available') {
                    throw new \Exception("Meja {$table->table_number} sedang terisi pelanggan lain.");
                }

                $today = now()->format('Ymd');
                $lastOrderToday = Order::whereDate('created_at', today())
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                $nextSequence = 1;
                if ($lastOrderToday && preg_match('/-(\d+)$/', $lastOrderToday->transaction_number, $matches)) {
                    $nextSequence = ((int) $matches[1]) + 1;
                }

                $transactionNumber = 'TRX-' . $today . '-' . str_pad($nextSequence, 4, '0', STR_PAD_LEFT);

                $order = Order::create([
                    'transaction_number' => $transactionNumber,
                    'table_id' => $table->id,
                    'user_id' => $request->user()->id,
                    'customer_name' => $validated['customer_name'] ?? 'Pelanggan Meja ' . $table->table_number,
                    'status' => 'ordered',
                    'is_cooked' => false,
                    'total_amount' => 0,
                    'notes' => $validated['notes'] ?? null,
                ]);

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
                        'unit_price' => $menu->price,
                        'subtotal' => $subtotal,
                        'notes' => $itemData['notes'] ?? null,
                        'status' => 'active',
                    ]);
                }

                $order->update(['total_amount' => $totalAmount]);
                $table->update(['status' => 'occupied']);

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

    public function cancel(Request $request, Order $order)
    {
        $validated = $request->validate([
            'cancel_reason' => 'required|string|min:3|max:255',
        ]);

        $user = $request->user();

        if (in_array($order->status, ['already_paid', 'paid', 'cancelled'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan yang sudah dibayar atau dibatalkan tidak dapat di-cancel.',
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
     * Chef menandai makanan selesai disiapkan:
     * - Jika belum bayar ('ordered') -> 'prepared'
     * - Jika sudah bayar di awal ('already_paid') -> 'paid' (dan meja dikosongkan setelah makanan selesai)
     */
    public function markAsPrepared(Request $request, Order $order)
    {
        if ($order->is_cooked || $order->status === 'cancelled') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan ini sudah selesai dimasak atau telah dibatalkan.',
            ], 400);
        }

        $activeItemsCount = $order->items()->where('status', 'active')->count();
        if ($activeItemsCount === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada item menu aktif pada pesanan ini.',
            ], 400);
        }

        DB::transaction(function () use ($order, $request) {
            $newStatus = $order->status === 'already_paid' ? 'paid' : 'prepared';

            $order->update([
                'status' => $newStatus,
                'is_cooked' => true,
            ]);

            // Jika status menjadi 'paid' penuh, pastikan meja tersedia kembali
            if ($newStatus === 'paid' && $order->table) {
                $order->table->update(['status' => 'available']);
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $request->user()->id,
                'status' => $newStatus,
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