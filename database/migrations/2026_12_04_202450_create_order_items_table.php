<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->onDelete('cascade');
            $table->foreignId('menu_id')->constrained('menus')->onDelete('restrict');
            $table->integer('quantity');
            $table->decimal('unit_price', 12, 2); // Snapshot harga saat transaksi dibuat
            $table->decimal('subtotal', 12, 2);   // quantity * unit_price
            $table->string('notes')->nullable();
            $table->enum('status', ['active', 'voided'])->default('active');
            $table->string('void_reason')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->onDelete('restrict');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};