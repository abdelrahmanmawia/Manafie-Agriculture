<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// When the account closed the "Bienvenue" card (its first steps, GuideService::bienvenue()).
// Accounts that already exist are marked as having seen it: the card is for new accounts; the
// guide itself stays one click away in the sidebar for everyone.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('guide_vu_at')->nullable()->after('acces_achats');
        });

        DB::table('users')->update(['guide_vu_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('guide_vu_at');
        });
    }
};
