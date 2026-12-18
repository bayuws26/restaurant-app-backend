<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status::text = ANY (ARRAY['ordered'::character varying, 'prepared'::character varying, 'already_paid'::character varying, 'paid'::character varying, 'cancelled'::character varying]::text[]))");

        DB::statement("ALTER TABLE order_status_histories DROP CONSTRAINT IF EXISTS order_status_histories_status_check");
        DB::statement("ALTER TABLE order_status_histories ADD CONSTRAINT order_status_histories_status_check CHECK (status::text = ANY (ARRAY['ordered'::character varying, 'prepared'::character varying, 'already_paid'::character varying, 'paid'::character varying, 'cancelled'::character varying]::text[]))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status::text = ANY (ARRAY['ordered'::character varying, 'prepared'::character varying, 'paid'::character varying, 'cancelled'::character varying]::text[]))");

        DB::statement("ALTER TABLE order_status_histories DROP CONSTRAINT IF EXISTS order_status_histories_status_check");
        DB::statement("ALTER TABLE order_status_histories ADD CONSTRAINT order_status_histories_status_check CHECK (status::text = ANY (ARRAY['ordered'::character varying, 'prepared'::character varying, 'paid'::character varying, 'cancelled'::character varying]::text[]))");
    }
};