<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workbook_batches', function (Blueprint $table) {
            $table->uuid('upload_token')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('workbook_batches', function (Blueprint $table) {
            $table->dropIndex(['upload_token']);
            $table->dropColumn('upload_token');
        });
    }
};
