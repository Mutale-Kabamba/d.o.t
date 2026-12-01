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
        Schema::table('activity_entries', function (Blueprint $table) {
            if (!Schema::hasColumn('activity_entries', 'status')) {
                $table->string('status', 20)->default('submitted')->index()->after('token');
            }
            $table->foreignId('project_id')->nullable()->change();
            $table->string('activity_title')->nullable()->change();
            $table->date('activity_date')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activity_entries', function (Blueprint $table) {
            if (Schema::hasColumn('activity_entries', 'status')) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            }
        });
    }
};
