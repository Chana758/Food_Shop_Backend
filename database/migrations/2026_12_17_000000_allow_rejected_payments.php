<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * payments.status was made without 'rejected', so PostgreSQL refused to cancel an order that had a
 * pending payment. The allowed values are kept in the code (PaymentController) from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_status_check');

            return;
        }

        Schema::table('payments', fn (Blueprint $table) => $table->string('status')->default('pending')->change());
    }

    public function down(): void
    {
        // Nothing: putting the old list back would fail on rejected payments
    }
};
