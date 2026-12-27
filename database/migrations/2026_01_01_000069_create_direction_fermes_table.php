<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The group's management reads several farms: a "direction" account (users.role) reads every
     * farm (users.toutes_fermes, new farms included) or the ones listed here — never writes.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('toutes_fermes')->default(false)->after('enterprise_id');
        });
        Schema::create('direction_fermes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'farm_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('direction_fermes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('toutes_fermes');
        });
    }
};
