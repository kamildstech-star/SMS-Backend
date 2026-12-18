<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_categories', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id')->constrained()->restrictOnDelete();
            $t->string('code', 40);
            $t->string('name', 160);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['school_id', 'id'], 'inv_category_scope');
            $t->unique(['school_id', 'code'], 'inv_category_code');
        });
        Schema::table('inventory_items', function (Blueprint $t): void {
            $t->unsignedBigInteger('category_id')->nullable();
            $t->foreign(['school_id', 'category_id'])
                ->references(['school_id', 'id'])->on('inventory_categories')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_categories')->exists()) {
            throw new RuntimeException('Restore the verified backup instead of dropping inventory categories.');
        }
        Schema::table('inventory_items', function (Blueprint $t): void {
            $t->dropForeign(['school_id', 'category_id']);
            $t->dropColumn('category_id');
        });
        Schema::dropIfExists('inventory_categories');
    }
};
