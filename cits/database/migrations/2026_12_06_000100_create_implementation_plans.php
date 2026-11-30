<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('implementation_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects');
            $table->string('name');
            $table->uuid('request_key');
            $table->unique(['project_id', 'request_key']);
            $table->unsignedInteger('buffer_days');
            $table->foreignId('created_by')->constrained('users');
            $table->unsignedInteger('revision');
        });
        Schema::create('plan_phases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('implementation_plans');
            $table->string('name');
        });
        Schema::create('plan_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('implementation_plans');
            $table->foreignId('phase_id')->constrained('plan_phases');
            $table->string('kind', 32);
            $table->string('title');
            $table->foreignId('owner_id')->constrained('users');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->text('criterion');
            $table->date('forecast_on')->nullable();
            $table->date('actual_on')->nullable();
            $table->text('risk_note')->nullable();
            $table->json('exception_days')->nullable();
            $table->json('participation_days')->nullable();
        });
        Schema::create('plan_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('plan_tasks');
            $table->foreignId('predecessor_id')->constrained('plan_tasks');
            $table->unique(['task_id', 'predecessor_id']);
        });
        Schema::create('plan_issue_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('implementation_plans');
            $table->foreignId('task_id')->nullable()->constrained('plan_tasks');
            $table->string('decision', 32);
            $table->boolean('scope_added');
            $table->text('reason')->nullable();
            $table->foreignId('meeting_item_id')->nullable()->constrained('meeting_items')->nullOnDelete();
            $table->foreignId('decided_by')->constrained('users');
            $table->unique(['issue_id']);
        });
        Schema::create('plan_issue_impacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('plan_tasks');
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->text('waiver_reason')->nullable();
            $table->foreignId('waived_by')->nullable()->constrained('users');
            $table->dateTime('waived_at')->nullable();
            $table->unique(['task_id', 'issue_id']);
        });
        Schema::create('plan_waivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('plan_tasks');
            $table->string('issue_no');
            $table->text('reason');
            $table->foreignId('approved_by')->constrained('users');
            $table->dateTime('approved_at');
        });
        Schema::create('plan_baselines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('implementation_plans');
            $table->unsignedInteger('version');
            $table->text('reason');
            $table->foreignId('published_by')->constrained('users');
            $table->dateTime('published_at');
            $table->json('snapshot');
            $table->unique(['plan_id', 'version']);
        });
        Schema::create('plan_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('plan_tasks');
            $table->string('contact');
            $table->text('next_action');
            $table->foreignId('owner_id')->constrained('users');
            $table->date('follow_on');
            $table->text('outcome')->nullable();
            $table->foreignId('recorded_by')->constrained('users');
            $table->dateTime('recorded_at');
            $table->dateTime('closed_at')->nullable();
        });
    }
};
