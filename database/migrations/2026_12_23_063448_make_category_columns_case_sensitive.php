<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Названия категорий сравниваются с витриной точно: в ней есть категории, различающиеся только регистром букв
     * («Фен» и «ФЕН»), а обычное сравнение MySQL считает их одной и не даёт сохранить обе.
     */
    public function up(): void
    {
        $this->collate('utf8mb4_bin');
    }

    public function down(): void
    {
        $this->collate('utf8mb4_unicode_ci');
    }

    private function collate(string $collation): void
    {
        // В SQLite сравнение строк и так точное.
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['user_categories', 'role_permission_categories'] as $name) {
            if (Schema::hasTable($name)) {
                Schema::table($name, static function (Blueprint $table) use ($collation): void {
                    $table->string('category', 255)->collation($collation)->change();
                });
            }
        }
    }
};
