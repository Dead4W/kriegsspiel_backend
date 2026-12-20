<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('room_chats', 'data') || Schema::hasColumn('room_chats', 'text')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE room_chats RENAME COLUMN "data" TO "text"');
            return;
        }

        Schema::table('room_chats', function ($table) {
            $table->renameColumn('data', 'text');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('room_chats', 'text') || Schema::hasColumn('room_chats', 'data')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE room_chats RENAME COLUMN "text" TO "data"');
            return;
        }

        Schema::table('room_chats', function ($table) {
            $table->renameColumn('text', 'data');
        });
    }
};
