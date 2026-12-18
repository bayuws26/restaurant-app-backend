<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\RestaurantTable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $query = Payment::with([
            'order.table:id,table_number',
            'cashier:id,name',
        ]);

        $query->when($request->payment_method, function ($q, $method) {
            $q->where('payment_method', $method);
        });

        if ($request->boolean('has_refund')) {
            $query->where('refunded_amount', '>', 0);
        }

        $payments = $query->latest('paid_at')->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => 'success',
            'data' => $payments,
        ]);
    }

    /**
     * Memproses pembayaran pesanan:
     * - Jika sudah dimasak (prepared / is_cooked=true) -> status menjadi 'paid' & meja dikosongkan
     * - Jika belum dimasak (ordered / is_cooked=false) -> status menjadi 'already_paid'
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
                $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

                if (in_array($lockedOrder->status, ['already_paid', 'paid']) || $lockedOrder->payment()->exists()) {
                    throw new \Exception('Pesanan ini sudah dibayar sebelumnya dan tidak dapat dibayar kembali.');
                }

                if (!in_array($lockedOrder->status, ['ordered', 'prepared'])) {
                    throw new \Exception("Pesanan tidak dapat dibayar karena berstatus '{$lockedOrder->status}'.");
                }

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

                Payment::create([
                    'order_id' => $lockedOrder->id,
                    'cashier_id' => $request->user()->id,
                    'payment_method' => $validated['payment_method'],
                    'amount_paid' => $amountPaid,
                    'change_amount' => $changeAmount,
                    'reference_number' => $validated['reference_number'] ?? null,
                    'paid_at' => now(),
                ]);

                // Tentukan status: 'paid' jika sudah dimasak, 'already_paid' jika belum selesai dimasak
                $isCooked = (bool) $lockedOrder->is_cooked || $lockedOrder->status === 'prepared';
                $targetStatus = $isCooked ? 'paid' : 'already_paid';

                $lockedOrder->update([
                    'status' => $targetStatus,
                    'total_amount' => $totalBill,
                ]);

                // Kosongkan meja jika sudah selesai dimasak dan dibayar ('paid')
                if ($targetStatus === 'paid') {
                    $table = RestaurantTable::lockForUpdate()->find($lockedOrder->table_id);
                    if ($table) {
                        $table->update(['status' => 'available']);
                    }
                }

                $noteSuffix = $targetStatus === 'already_paid'
                    ? ' (Already Paid - menunggu masakan selesai)'
                    : ' (Paid Lunas)';

                OrderStatusHistory::create([
                    'order_id' => $lockedOrder->id,
                    'changed_by' => $request->user()->id,
                    'status' => $targetStatus,
                    'notes' => 'Pembayaran via ' . strtoupper($validated['payment_method']) . ' oleh ' . $request->user()->name . $noteSuffix,
                ]);

                return $lockedOrder->load(['table:id,table_number', 'items.menu:id,name', 'payment.cashier:id,name']);
            });

            return response()->json([
                'status' => 'success',
                'message' => $result->status === 'already_paid'
                    ? 'Pembayaran dicatat (ALREADY PAID). Pesanan tetap aktif di dapur hingga selesai dimasak.'
                    : 'Pembayaran lunas (PAID) berhasil dicatat.',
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

    public function voidItem(Request $request, Order $order, OrderItem $item)
    {
        $validated = $request->validate([
            'void_reason' => 'required|string|min:3|max:255',
            'quantity' => 'nullable|integer|min:1',
        ]);

        if ($item->order_id !== $order->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Item tidak sesuai dengan nomor pesanan.',
            ], 400);
        }

        if (in_array($order->status, ['already_paid', 'paid', 'cancelled'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan sudah dibayar atau dibatalkan. Gunakan fitur Refund untuk pesanan yang sudah dibayar.',
            ], 400);
        }

        if ($item->status === 'voided') {
            return response()->json([
                'status' => 'error',
                'message' => 'Item ini sudah di-void sebelumnya.',
            ], 400);
        }

        $voidQty = (int) ($validated['quantity'] ?? $item->quantity);

        if ($voidQty > $item->quantity) {
            return response()->json([
                'status' => 'error',
                'message' => "Jumlah void ({$voidQty}) melebihi jumlah pesanan aktif ({$item->quantity}).",
            ], 422);
        }

        DB::transaction(function () use ($order, $item, $voidQty, $validated, $request) {
            if ($voidQty === (int) $item->quantity) {
                $item->update([
                    'status' => 'voided',
                    'void_reason' => $validated['void_reason'],
                    'voided_by' => $request->user()->id,
                ]);
            } else {
                $remainingQty = (int) $item->quantity - $voidQty;
                $item->update([
                    'quantity' => $remainingQty,
                    'subtotal' => $remainingQty * (float) $item->unit_price,
                ]);

                OrderItem::create([
                    'order_id' => $order->id,
                    'menu_id' => $item->menu_id,
                    'quantity' => $voidQty,
                    'unit_price' => $item->unit_price,
                    'subtotal' => $voidQty * (float) $item->unit_price,
                    'notes' => $item->notes,
                    'status' => 'voided',
                    'void_reason' => $validated['void_reason'],
                    'voided_by' => $request->user()->id,
                ]);
            }

            $newTotal = $order->items()->where('status', 'active')->sum('subtotal');
            $order->update(['total_amount' => $newTotal]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $request->user()->id,
                'status' => $order->status,
                'notes' => "Void {$voidQty}x '{$item->menu?->name}': {$validated['void_reason']}",
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => "{$voidQty}x item berhasil di-void dan total tagihan diperbarui.",
            'data' => $order->fresh(['items.menu:id,name']),
        ]);
    }

    public function refundItem(Request $request, Order $order, OrderItem $item)
    {
        $validated = $request->validate([
            'refund_reason' => 'required|string|min:3|max:255',
            'quantity' => 'nullable|integer|min:1',
        ]);

        if (!in_array($order->status, ['already_paid', 'paid']) || !$order->payment) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fitur refund hanya berlaku untuk pesanan yang sudah dibayar (already_paid / paid).',
            ], 400);
        }

        if ($item->order_id !== $order->id || $item->status === 'voided') {
            return response()->json([
                'status' => 'error',
                'message' => 'Item tidak valid atau sudah pernah di-void/refund.',
            ], 400);
        }

        $refundQty = (int) ($validated['quantity'] ?? $item->quantity);

        if ($refundQty > $item->quantity) {
            return response()->json([
                'status' => 'error',
                'message' => "Jumlah refund ({$refundQty}) melebihi jumlah item aktif ({$item->quantity}).",
            ], 422);
        }

        $refundAmount = $refundQty * (float) $item->unit_price;

        DB::transaction(function () use ($order, $item, $refundQty, $refundAmount, $validated, $request) {
            if ($refundQty === (int) $item->quantity) {
                $item->update([
                    'status' => 'voided',
                    'void_reason' => $validated['refund_reason'],
                    'voided_by' => $request->user()->id,
                ]);
            } else {
                $remainingQty = (int) $item->quantity - $refundQty;
                $item->update([
                    'quantity' => $remainingQty,
                    'subtotal' => $remainingQty * (float) $item->unit_price,
                ]);

                OrderItem::create([
                    'order_id' => $order->id,
                    'menu_id' => $item->menu_id,
                    'quantity' => $refundQty,
                    'unit_price' => $item->unit_price,
                    'subtotal' => $refundAmount,
                    'notes' => $item->notes,
                    'status' => 'voided',
                    'void_reason' => $validated['refund_reason'],
                    'voided_by' => $request->user()->id,
                ]);
            }

            $payment = $order->payment;
            $newRefundedTotal = (float) $payment->refunded_amount + $refundAmount;
            $newOrderTotal = max(0, (float) $order->total_amount - $refundAmount);

            $combinedReason = $payment->refund_reason
                ? $payment->refund_reason . '; ' . "{$refundQty}x {$item->menu?->name}: {$validated['refund_reason']}"
                : "{$refundQty}x {$item->menu?->name}: {$validated['refund_reason']}";

            $payment->update([
                'refunded_amount' => $newRefundedTotal,
                'refund_reason' => $combinedReason,
                'refunded_at' => now(),
            ]);

            $order->update(['total_amount' => $newOrderTotal]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $request->user()->id,
                'status' => $order->status,
                'notes' => "Refund {$refundQty}x '{$item->menu?->name}' (Rp " . number_format($refundAmount, 0, ',', '.') . "): {$validated['refund_reason']}",
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => "Pengembalian dana untuk {$refundQty}x item (Rp " . number_format($refundAmount, 0, ',', '.') . ") berhasil dicatat.",
            'data' => $order->fresh(['items.menu:id,name', 'payment']),
        ]);
    }
}