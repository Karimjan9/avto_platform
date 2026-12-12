<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->index(['buyer_id', 'last_message_at', 'last_message_id'], 'chat_buyer_inbox');
            $table->index(['seller_id', 'last_message_at', 'last_message_id'], 'chat_seller_inbox');
        });
        DB::table('marketplace_conversations')->whereNull('last_message_id')->update([
            'last_message_id' => DB::raw('(SELECT MAX(id) FROM marketplace_messages WHERE conversation_id = marketplace_conversations.id)'),
        ]);
        Schema::table('marketplace_messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'id', 'sender_id'], 'chat_unread_cover');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_messages', fn (Blueprint $table) => $table->dropIndex('chat_unread_cover'));
        Schema::table('marketplace_conversations', function (Blueprint $table) {
            $table->dropIndex('chat_buyer_inbox');
            $table->dropIndex('chat_seller_inbox');
            $table->dropColumn('last_message_id');
        });
    }
};
