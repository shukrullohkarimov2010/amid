<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('one_c_settings', function (Blueprint $table) {
            $table->id();
            $table->string('base_url', 500)->default('http://localhost/1c/hs');
            $table->string('odata_url', 500)->default('http://localhost/1c/odata/standard.odata');
            $table->string('username', 255)->default('exchange');
            $table->text('password')->nullable()->comment('Encrypted password');
            $table->string('departments_endpoint', 255)->default('Catalog_Departments');
            $table->string('stock_endpoint', 255)->default('Register_StockBalances');
            $table->string('sales_endpoint', 255)->default('Document_Sales');
            $table->string('documents_endpoint', 255)->default('Document_Invoices');
            $table->string('employees_endpoint', 255)->default('Catalog_Employees');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('one_c_settings');
    }
};
