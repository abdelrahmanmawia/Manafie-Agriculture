<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the bill is for, in one line (its items, its work, its period), apart from the notes. */
    public function up(): void
    {
        Schema::table('factures', function (Blueprint $table) {
            $table->string('designation', 255)->nullable()->after('numero');
        });
    }

    public function down(): void
    {
        Schema::table('factures', function (Blueprint $table) {
            $table->dropColumn('designation');
        });
    }
};
