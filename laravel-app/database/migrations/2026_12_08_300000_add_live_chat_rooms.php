<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Live rooms: chat_rooms.keeps_history = false means messages are delivered over the websocket
 * and never stored (no history, nothing to page, nothing to mark read).
 *
 * - Each workspace's default "Global" room becomes live; the messages it kept so far, and its
 *   read markers, are removed so its history really is gone.
 * - Announcements and every other room keep their history (the default).
 * - The seeded "Front desk" demo room is removed (only the seeded one: created by nobody), with
 *   its messages, room mutes and read markers (cascading foreign keys).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_rooms', function (Blueprint $table) {
            $table->boolean('keeps_history')->default(true)->after('is_locked');
        });

        $liveRooms = DB::table('chat_rooms')->where('is_default', true)->pluck('id');

        if ($liveRooms->isNotEmpty()) {
            DB::table('chat_rooms')->whereIn('id', $liveRooms)->update(['keeps_history' => false, 'updated_at' => now()]);
            // Soft-deleted rows included: "no history" leaves nothing behind
            DB::table('chat_messages')->whereIn('room_id', $liveRooms)->delete();
            DB::table('chat_room_reads')->whereIn('room_id', $liveRooms)->delete();
        }

        DB::table('chat_rooms')
            ->where('slug', 'front-desk')
            ->whereNull('created_by')
            ->whereIn('tenant_id', DB::table('tenants')->where('type', 'doctor')->select('id'))
            ->delete();
    }

    public function down(): void
    {
        // Removed messages and the demo room are not restored (rerun ChatDemoSeeder for demo data)
        Schema::table('chat_rooms', function (Blueprint $table) {
            $table->dropColumn('keeps_history');
        });
    }
};
