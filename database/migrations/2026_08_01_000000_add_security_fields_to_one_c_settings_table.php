<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->boolean('verify_ssl')->default(true)->after('test_method');
            $table->string('ca_bundle_path', 500)->nullable()->after('verify_ssl');
            $table->foreignId('updated_by')->nullable()->after('ca_bundle_path')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('one_c_settings', function (Blueprint $table): void {
            $table->dropForeign(['updated_by']);
            $table->dropColumn(['verify_ssl', 'ca_bundle_path', 'updated_by']);
        });
    }
};
