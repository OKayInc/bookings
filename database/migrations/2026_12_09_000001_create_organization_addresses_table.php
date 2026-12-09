<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_addresses', function (Blueprint $table): void {
            $table->binary('id', 16, true)->primary();
            $table->binary('organization_id', 16, true);
            $table->string('label', 120);
            $table->text('formatted_address');
            $table->text('google_place_id');
            $table->timestamp('verified_at', 6);
            $table->timestamps(6);

            $table->index('organization_id', 'oa_org_idx');
            $table->foreign('organization_id', 'oa_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_addresses');
    }
};
