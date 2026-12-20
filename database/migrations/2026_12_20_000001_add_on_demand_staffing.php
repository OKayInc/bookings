<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('resource_groups', function (Blueprint $table): void {
            $table->binary('id', 16, true)->primary();
            $table->binary('organization_id', 16, true);
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->string('escalation_mode', 16)->default('manual');
            $table->unsignedInteger('response_timeout_minutes')->default(120);
            $table->unsignedInteger('cutoff_minutes')->default(60);
            $table->unsignedInteger('max_invitations')->default(20);
            $table->timestamps(6);
            $table->unique(['organization_id', 'name'], 'resource_groups_org_name_uq');
            $table->foreign('organization_id', 'resource_groups_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('resource_group_members', function (Blueprint $table): void {
            $table->binary('resource_group_id', 16, true);
            $table->binary('resource_id', 16, true);
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('automatic_eligible')->default(true);
            $table->timestamps(6);
            $table->primary(['resource_group_id', 'resource_id'], 'resource_group_members_pk');
            $table->foreign('resource_group_id', 'resource_group_members_group_fk')->references('id')->on('resource_groups')->cascadeOnDelete();
            $table->foreign('resource_id', 'resource_group_members_resource_fk')->references('id')->on('resources')->cascadeOnDelete();
        });

        Schema::create('appointment_type_staffing_groups', function (Blueprint $table): void {
            $table->binary('id', 16, true)->primary();
            $table->binary('appointment_type_id', 16, true);
            $table->binary('resource_group_id', 16, true);
            $table->unsignedInteger('minimum_staff')->default(0);
            $table->unsignedInteger('desired_staff')->default(1);
            $table->string('legacy_replacement_group', 80)->nullable();
            $table->timestamps(6);
            $table->unique(['appointment_type_id', 'resource_group_id'], 'type_staffing_group_uq');
            $table->foreign('appointment_type_id', 'type_staffing_type_fk')->references('id')->on('appointment_types')->cascadeOnDelete();
            $table->foreign('resource_group_id', 'type_staffing_group_fk')->references('id')->on('resource_groups')->cascadeOnDelete();
        });

        Schema::create('appointment_type_staffing_candidates', function (Blueprint $table): void {
            $table->binary('staffing_rule_id', 16, true);
            $table->binary('resource_id', 16, true);
            $table->primary(['staffing_rule_id', 'resource_id'], 'type_staffing_candidates_pk');
            $table->foreign('staffing_rule_id', 'type_staffing_candidates_rule_fk')->references('id')->on('appointment_type_staffing_groups')->cascadeOnDelete();
            $table->foreign('resource_id', 'type_staffing_candidates_resource_fk')->references('id')->on('resources')->cascadeOnDelete();
        });

        Schema::create('staffing_requests', function (Blueprint $table): void {
            $table->binary('id', 16, true)->primary();
            $table->binary('organization_id', 16, true);
            $table->binary('appointment_id', 16, true);
            $table->binary('resource_group_id', 16, true);
            $table->string('group_name', 80);
            $table->unsignedInteger('minimum_staff');
            $table->unsignedInteger('desired_staff');
            $table->string('escalation_mode', 16);
            $table->unsignedInteger('response_timeout_minutes');
            $table->unsignedInteger('cutoff_minutes');
            $table->unsignedInteger('max_invitations');
            $table->string('legacy_replacement_group', 80)->nullable();
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->string('status', 32)->default('waiting');
            $table->dateTime('activated_at_utc', 6)->nullable();
            $table->dateTime('closed_at_utc', 6)->nullable();
            $table->boolean('automatic_paused')->default(false);
            $table->timestamps(6);
            $table->unique(['appointment_id', 'resource_group_id'], 'staffing_request_group_uq');
            $table->index(['status', 'starts_at_utc'], 'staffing_request_due_idx');
            $table->foreign('organization_id', 'staffing_request_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('appointment_id', 'staffing_request_appointment_fk')->references('id')->on('appointments')->cascadeOnDelete();
            $table->foreign('resource_group_id', 'staffing_request_group_fk')->references('id')->on('resource_groups')->restrictOnDelete();
        });

        Schema::create('staffing_invitations', function (Blueprint $table): void {
            $table->binary('id', 16, true)->primary();
            $table->binary('staffing_request_id', 16, true);
            $table->binary('resource_id', 16, true);
            $table->binary('person_id', 16, true);
            $table->binary('invited_by_person_id', 16, true)->nullable();
            $table->string('origin', 16)->default('on_demand');
            $table->boolean('owns_allocation')->default(false);
            $table->string('status', 32)->default('waiting');
            $table->binary('response_token_hash', 32, true)->nullable();
            $table->dateTime('expires_at_utc', 6)->nullable();
            $table->dateTime('notification_sent_at_utc', 6)->nullable();
            $table->dateTime('responded_at_utc', 6)->nullable();
            $table->text('response_note')->nullable();
            $table->timestamps(6);
            $table->unique(['staffing_request_id', 'resource_id'], 'staffing_invitation_resource_uq');
            $table->index(['status', 'expires_at_utc'], 'staffing_invitation_due_idx');
            $table->foreign('staffing_request_id', 'staffing_invitation_request_fk')->references('id')->on('staffing_requests')->cascadeOnDelete();
            $table->foreign('resource_id', 'staffing_invitation_resource_fk')->references('id')->on('resources')->restrictOnDelete();
            $table->foreign('person_id', 'staffing_invitation_person_fk')->references('id')->on('persons')->restrictOnDelete();
            $table->foreign('invited_by_person_id', 'staffing_invitation_inviter_fk')->references('id')->on('persons')->nullOnDelete();
        });

        // Existing appointments remain NULL. Only the creation path opts new sessions in.
        Schema::table('appointments', function (Blueprint $table): void {
            $table->dateTime('staffing_snapshotted_at_utc', 6)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('staffing_requests') && DB::table('staffing_requests')->exists()) {
            throw new RuntimeException('On-demand staffing has been used. Keep this additive schema when reverting application code; do not erase live staffing requests or their history.');
        }

        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('staffing_snapshotted_at_utc'));
        Schema::dropIfExists('staffing_invitations');
        Schema::dropIfExists('staffing_requests');
        Schema::dropIfExists('appointment_type_staffing_candidates');
        Schema::dropIfExists('appointment_type_staffing_groups');
        Schema::dropIfExists('resource_group_members');
        Schema::dropIfExists('resource_groups');
    }
};
