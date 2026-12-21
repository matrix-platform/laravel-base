<?php //>

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MatrixPlatform\Database\Schema\BaseBlueprint;

return new class extends Migration {

    public function up(): void {
        Schema::create('base_unit', function (BaseBlueprint $table) {
            $table->primaryKey();
            $table->integer('parent_id')->nullable();
            $table->translatable('title');
            $table->jsonb('data')->nullable();
            $table->schedules();
            $table->ranking();
            $table->auditings();

            $table->index(['parent_id']);
        });

        Schema::table('base_unit', function (BaseBlueprint $table) {
            $table->foreign('parent_id')->references('id')->on('base_unit');
        });

        Schema::create('base_group_unit', function (BaseBlueprint $table) {
            $table->primaryKey();
            $table->integer('group_id');
            $table->integer('unit_id');
            $table->jsonb('permissions')->nullable();
            $table->auditings();

            $table->unique(['group_id', 'unit_id']);
            $table->index(['unit_id']);
            $table->foreign('group_id')->references('id')->on('base_group');
            $table->foreign('unit_id')->references('id')->on('base_unit');
        });

        Schema::create('base_user_unit', function (BaseBlueprint $table) {
            $table->primaryKey();
            $table->integer('user_id');
            $table->integer('unit_id');
            $table->jsonb('group_ids')->nullable();
            $table->jsonb('permissions')->nullable();
            $table->auditings();

            $table->unique(['user_id', 'unit_id']);
            $table->index(['unit_id']);
            $table->foreign('user_id')->references('id')->on('base_user');
            $table->foreign('unit_id')->references('id')->on('base_unit');
        });
    }

    public function down(): void {
        Schema::dropIfExists('base_user_unit');
        Schema::dropIfExists('base_group_unit');
        Schema::dropIfExists('base_unit');
    }

};
