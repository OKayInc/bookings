<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointment_types', function (Blueprint $table): void {
            $table->binary('default_address_id', 16, true)->nullable();
            $table->foreign('default_address_id', 'at_default_address_fk')
                ->references('id')->on('organization_addresses')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appointment_types', function (Blueprint $table): void {
            $table->dropForeign('at_default_address_fk');
            $table->dropColumn('default_address_id');
        });
    }
};
