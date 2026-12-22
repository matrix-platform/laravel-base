<?php //>

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MatrixPlatform\Database\Schema\BaseBlueprint;

return new class extends Migration {

    public function up(): void {
        Schema::create('base_export', function (BaseBlueprint $table) {
            $table->primaryKey();
            $table->text('prefix');
            $table->jsonb('params');
            $table->jsonb('input');
            $table->text('title');
            $table->integer('unit_id')->nullable();
            $table->smallInteger('status');
            $table->integer('row_count')->nullable();
            $table->text('path')->nullable();
            $table->text('error')->nullable();
            $table->auditings();

            $table->index(['creator_id']);
        });
    }

    public function down(): void {
        Schema::dropIfExists('base_export');
    }

};
