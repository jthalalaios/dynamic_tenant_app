<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - tenants.currency: the workspace's default currency for new products, orders and fees.
 * - users.currency: the currency a member wants amounts displayed in (null = the workspace's).
 *
 * Neither is filtered or sorted on, so neither needs an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->char('currency', 3)->default('EUR')->after('locale');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->char('currency', 3)->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('currency'));
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('currency'));
    }
};
