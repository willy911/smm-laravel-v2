<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Guard driver: MODIFY COLUMN ... ENUM() adalah sintaks MySQL.
        // Di sqlite (testing) kolom enum diwakili VARCHAR sehingga tidak perlu diubah.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE service_category_groups
                MODIFY COLUMN type ENUM('emoji', 'icon', 'image') NOT NULL
            ");
        }

        if (!Schema::hasColumn('service_category_groups', 'image')) {
            Schema::table('service_category_groups', function (Blueprint $table) {
                $table->string('image')->nullable()->after('type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('service_category_groups', 'image')) {
            Schema::table('service_category_groups', function (Blueprint $table) {
                $table->dropColumn('image');
            });
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE service_category_groups
                MODIFY COLUMN type ENUM('emoji', 'icon') NOT NULL
            ");
        }
    }
};
