<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_archives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('implementation_plans');
            $table->foreignId('archived_by')->constrained('users');
            $table->dateTime('archived_at');
            $table->foreignId('restored_by')->nullable()->constrained('users');
            $table->dateTime('restored_at')->nullable();
            $table->text('restore_reason')->nullable();
            $table->index(['plan_id', 'restored_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_archives');
    }
};
