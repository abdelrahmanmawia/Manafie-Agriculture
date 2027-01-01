<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The history of a worker's file (EmployeeObserver): who created, changed or removed it, when,
 * and the identity and pay fields before and after — a RIB changed to someone else's account
 * before pay day shows here. Like pointage_changes it outlives the worker: no foreign key to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->index();
            $table->unsignedBigInteger('farm_id')->nullable()->index();
            $table->string('action', 10); // created | updated | deleted
            $table->json('avant')->nullable();
            $table->json('apres')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_changes');
    }
};
