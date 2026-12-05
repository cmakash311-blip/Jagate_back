<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('societies', function (Blueprint $table): void {
            $table->text('rules_and_regulations')->nullable()->after('gst_number');
        });
    }

    public function down(): void
    {
        Schema::table('societies', function (Blueprint $table): void {
            $table->dropColumn('rules_and_regulations');
        });
    }
};
