<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('unique_id', 20)->unique()->nullable()->after('id');
        });

        // Генерируем unique_id для существующих пользователей
        DB::table('users')->whereNull('unique_id')->orderBy('id')->each(function (object $user) {
            do {
                $uniqueId = 'U-'.strtoupper(Str::random(8));
            } while (DB::table('users')->where('unique_id', $uniqueId)->exists());

            DB::table('users')->where('id', $user->id)->update(['unique_id' => $uniqueId]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('unique_id');
        });
    }
};
