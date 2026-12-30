<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Keep existing reservations unchanged when the owner edits the resource.
    private const TABLES = ['resources', 'booking_hold_resources', 'appointment_resources'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->binary('responsible_user_id', 16, true)->nullable();
                $table->foreign('responsible_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['responsible_user_id']);
                $table->dropColumn('responsible_user_id');
            });
        }
    }
};
