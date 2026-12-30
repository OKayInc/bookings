<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['payment_transactions', 'payment_refunds'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('tip_amount_minor')->default(0);
            });
        }
        Schema::table('bookings', function (Blueprint $table): void {
            $table->unsignedBigInteger('tip_paid_minor')->default(0);
            $table->unsignedBigInteger('tip_refunded_minor')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn(['tip_paid_minor', 'tip_refunded_minor']);
        });
        foreach (['payment_transactions', 'payment_refunds'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('tip_amount_minor');
            });
        }
    }
};
