<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->nullable()->change();
            $table->string('kind', 15)->default('discount')->after('label');
            $table->date('starts_at')->nullable()->after('is_active');
            $table->date('ends_at')->nullable()->after('starts_at');
            $table->index(['branch_id', 'is_active', 'kind'], 'discounts_branch_active_kind_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE discounts ADD CONSTRAINT chk_discounts_kind CHECK (kind IN ('discount', 'promo'))");
            DB::statement('ALTER TABLE discounts ADD CONSTRAINT chk_discounts_dates CHECK (starts_at IS NULL OR ends_at IS NULL OR ends_at >= starts_at)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE discounts DROP CHECK chk_discounts_dates');
            DB::statement('ALTER TABLE discounts DROP CHECK chk_discounts_kind');
        }

        Schema::table('discounts', function (Blueprint $table): void {
            $table->dropIndex('discounts_branch_active_kind_index');
            $table->dropColumn(['kind', 'starts_at', 'ends_at']);
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
        });
    }
};
