<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visit fees: what the patient owes for an appointment, in any supported currency
 * (minor units). 0 = free / not billed through the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedBigInteger('fee_cents')->default(0)->after('notes');
            $table->char('currency', 3)->default('EUR')->after('fee_cents');
            $table->timestamp('paid_at')->nullable()->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn(['fee_cents', 'currency', 'paid_at']));
    }
};
