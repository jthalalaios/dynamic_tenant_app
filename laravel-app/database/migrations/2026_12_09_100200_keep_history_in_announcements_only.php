<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Live chat keeps no history: every room delivers messages over the websocket only, except each
 * workspace's Announcements room, which keeps its history (only administrators post there).
 *
 * - New rooms are live by default (ChatRoom's default; the column default too, except on SQLite).
 * - Existing rooms other than Announcements become live; the messages they kept, and their read
 *   markers, are removed so their history really is gone (soft-deleted rows included).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setDefault(false);

        $rooms = DB::table('chat_rooms')->where('slug', '!=', 'announcements')->pluck('id');

        foreach ($rooms->chunk(500) as $chunk) {
            DB::table('chat_messages')->whereIn('room_id', $chunk)->delete();
            DB::table('chat_room_reads')->whereIn('room_id', $chunk)->delete();
            DB::table('chat_rooms')->whereIn('id', $chunk)->update(['keeps_history' => false, 'updated_at' => now()]);
        }

        DB::table('chat_rooms')->where('slug', 'announcements')->update(['keeps_history' => true]);
    }

    public function down(): void
    {
        // Removed messages are not restored; rooms keep their current setting
        $this->setDefault(true);
    }

    /**
     * Column default for rows inserted without the model (ChatRoom defaults to live itself).
     * SQLite cannot alter a column: Laravel rebuilds the table, and dropping the old one would
     * cascade into chat_messages, so it is left alone there.
     */
    private function setDefault(bool $keepsHistory): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('chat_rooms', function (Blueprint $table) use ($keepsHistory) {
            $table->boolean('keeps_history')->default($keepsHistory)->change();
        });
    }
};
