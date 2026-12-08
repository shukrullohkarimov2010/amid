<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table) {
            $table->string('test_path', 500)->default('')->after('password');
            $table->string('test_method', 10)->default('GET')->after('test_path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table) {
            $table->dropColumn(['test_path', 'test_method']);
        });
    }
};
