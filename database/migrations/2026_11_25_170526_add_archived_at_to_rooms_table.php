<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A room is ARCHIVED first (hidden, history kept). Only an archived
        // room can be deleted permanently.
        Schema::table('rooms', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('location')->index();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });
    }
};
