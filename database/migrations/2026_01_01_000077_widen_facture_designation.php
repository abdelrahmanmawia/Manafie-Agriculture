<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A bill's designation is a list of articles now, one a line (the form's "+ Ajouter un article"):
// a repair bill's ten parts didn't fit in 255 characters.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factures', function (Blueprint $table) {
            $table->text('designation')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('factures', function (Blueprint $table) {
            $table->string('designation', 255)->nullable()->change();
        });
    }
};
