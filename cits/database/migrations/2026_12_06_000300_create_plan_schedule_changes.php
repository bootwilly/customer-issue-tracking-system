<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_schedule_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('implementation_plans');
            $table->foreignId('changed_by')->constrained('users');
            $table->dateTime('changed_at');
            $table->text('reason')->nullable();
            $table->json('changes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_schedule_changes');
    }
};
