<?php

namespace App\Http\Controllers\Api;

use App\Models\Order;
use App\Models\Payment;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use App\Models\RestaurantTable;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;

class PaymentController extends Controller
{
    /**
     * Menampilkan daftar riwayat pembayaran (Cashier & Manager)
     */
    public function index(Request $request)
    {
        $query = Payment::with([
            'order.table:id,table_number',
            'cashier:id,name',
        ]);

        $query->when($request->payment_method, function ($q, $method) {
            $q->where('payment_method', $method);
        });

        $payments = $query->latest('paid_at')->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => 'success',
            'data' => $payments,
        ]);
    }

    /**
     * Memproses pembayaran pesanan (prepared -> paid)
     * Hanya untuk role: cashier, manager
     */
    public function store(Request $request, Order $order)
    {
        $validated = $request->validate([
            'payment_method' => 'required|in:cash,transfer',
            'amount_paid' => 'required|numeric|min:0',
            'reference_number' => 'nullable|string|max:100',
        ]);

        if ($validated['payment_method'] === 'transfer' && empty($validated['reference_number'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Nomor referensi bukti transfer wajib diisi untuk pembayaran transfer.',
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($order, $validated, $request) {
                // 1. Kunci baris order agar tidak bisa diproses dua kasir bersamaan
                $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

                if ($lockedOrder->status === 'paid' || $lockedOrder->payment()->exists()) {
                    throw new \Exception('Pesanan ini sudah dibayar sebelumnya dan tidak dapat dibayar kembali.');
                }

                if ($lockedOrder->status !== 'prepared') {
                    throw new \Exception("Pesanan belum siap dibayar karena masih berstatus '{$lockedOrder->status}'. Pastikan Chef telah menyelesaikan pesanan.");
                }

                // 2. Hitung ulang total tagihan dari item yang aktif (bukan voided)
                $totalBill = (float) $lockedOrder->items()
                    ->where('status', 'active')
                    ->sum('subtotal');

                if ($totalBill <= 0) {
                    throw new \Exception('Total tagihan bernilai Rp 0. Tidak ada item aktif untuk dibayar.');
                }

                $amountPaid = (float) $validated['amount_paid'];

                if ($amountPaid < $totalBill) {
                    throw new \Exception('Nominal pembayaran kurang dari total tagihan (Rp ' . number_format($totalBill, 0, ',', '.') . ').');
                }

                $changeAmount = $validated['payment_method'] === 'cash'
                    ? $amountPaid - $totalBill
                    : 0;

                // 3. Simpan data pembayaran
                $payment = Payment::create([
                    'order_id' => $lockedOrder->id,
                    'cashier_id' => $request->user()->id,
                    'payment_method' => $validated['payment_method'],
                    'amount_paid' => $amountPaid,
                    'change_amount' => $changeAmount,
                    'reference_number' => $validated['reference_number'] ?? null,
                    'paid_at' => now(),
                ]);

                // 4. Perbarui status pesanan menjadi paid & sinkronkan total_amount
                $lockedOrder->update([
                    'status' => 'paid',
                    'total_amount' => $totalBill,
                ]);

                // 5. Kosongkan meja agar siap menerima pelanggan berikutnya
                $table = RestaurantTable::lockForUpdate()->find($lockedOrder->table_id);
                if ($table) {
                    $table->update(['status' => 'available']);
                }

                // 6. Catat audit trail di order_status_histories
                OrderStatusHistory::create([
                    'order_id' => $lockedOrder->id,
                    'changed_by' => $request->user()->id,
                    'status' => 'paid',
                    'notes' => 'Pembayaran lunas via ' . strtoupper($validated['payment_method']) . ' oleh ' . $request->user()->name,
                ]);

                return $lockedOrder->load(['table:id,table_number', 'items.menu:id,name', 'payment.cashier:id,name']);
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Pembayaran berhasil dicatat dan status meja kembali tersedia.',
                'data' => $result,
            ], 201);
        } catch (QueryException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaksi pembayaran ganda terdeteksi dan dibatalkan oleh sistem.',
            ], 409);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Void item yang tidak terantar sebelum pelanggan membayar
     */
    public function voidItem(Request $request, Order $order, OrderItem $item)
    {
        $validated = $request->validate([
            'void_reason' => 'required|string|min:3|max:255',
        ]);

        if ($item->order_id !== $order->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Item tidak sesuai dengan nomor pesanan.',
            ], 400);
        }

        if (in_array($order->status, ['paid', 'cancelled'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan sudah dibayar atau dibatalkan. Gunakan fitur Refund jika sudah dibayar.',
            ], 400);
        }

        if ($item->status === 'voided') {
            return response()->json([
                'status' => 'error',
                'message' => 'Item ini sudah di-void sebelumnya.',
            ], 400);
        }

        DB::transaction(function () use ($order, $item, $validated, $request) {
            $item->update([
                'status' => 'voided',
                'void_reason' => $validated['void_reason'],
                'voided_by' => $request->user()->id,
            ]);

            // Hitung ulang total tagihan pesanan
            $newTotal = $order->items()->where('status', 'active')->sum('subtotal');
            $order->update(['total_amount' => $newTotal]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $request->user()->id,
                'status' => $order->status,
                'notes' => "Void item '{$item->menu?->name}': {$validated['void_reason']}",
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Item berhasil di-void dan total tagihan telah diperbarui.',
            'data' => $order->fresh(['items.menu:id,name']),
        ]);
    }

    /**
     * Partial Refund jika pelanggan komplain setelah terlanjur membayar (status = paid)
     */
    public function refundItem(Request $request, Order $order, OrderItem $item)
    {
        $validated = $request->validate([
            'refund_reason' => 'required|string|min:3|max:255',
        ]);

        if ($order->status !== 'paid' || !$order->payment) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fitur refund hanya berlaku untuk pesanan yang sudah lunas (paid).',
            ], 400);
        }

        if ($item->order_id !== $order->id || $item->status === 'voided') {
            return response()->json([
                'status' => 'error',
                'message' => 'Item tidak valid atau sudah pernah di-void/refund.',
            ], 400);
        }

        DB::transaction(function () use ($order, $item, $validated, $request) {
            $item->update([
                'status' => 'voided',
                'void_reason' => $validated['refund_reason'],
                'voided_by' => $request->user()->id,
            ]);

            $payment = $order->payment;
            $newRefundedTotal = (float) $payment->refunded_amount + (float) $item->subtotal;
            $newOrderTotal = max(0, (float) $order->total_amount - (float) $item->subtotal);

            $payment->update([
                'refunded_amount' => $newRefundedTotal,
                'refund_reason' => $validated['refund_reason'],
                'refunded_at' => now(),
            ]);

            $order->update(['total_amount' => $newOrderTotal]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $request->user()->id,
                'status' => 'paid',
                'notes' => "Refund item '{$item->menu?->name}' (Rp " . number_format($item->subtotal, 0, ',', '.') . "): {$validated['refund_reason']}",
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Pengembalian dana (refund) berhasil dicatat.',
            'data' => $order->fresh(['items.menu:id,name', 'payment']),
        ]);
    }
}