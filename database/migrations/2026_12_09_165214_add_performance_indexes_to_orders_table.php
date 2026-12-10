<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['status', 'created_at'], 'idx_orders_status_created');
            $table->index('customer_name', 'idx_orders_customer_name');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index(['payment_method', 'paid_at'], 'idx_payments_method_paid');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_status_created');
            $table->dropIndex('idx_orders_customer_name');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('idx_payments_method_paid');
        });
    }
};
