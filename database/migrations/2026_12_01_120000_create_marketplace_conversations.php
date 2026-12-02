<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('listing_id')->constrained()->restrictOnDelete();
            $table->foreignId('buyer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('seller_id')->constrained('users')->restrictOnDelete();
            $table->json('listing_snapshot');
            $table->unsignedBigInteger('buyer_last_read_message_id')->nullable();
            $table->unsignedBigInteger('seller_last_read_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->unique(['listing_id', 'buyer_id'], 'conversation_listing_buyer_unique');
            $table->index(['buyer_id', 'last_message_at']);
            $table->index(['seller_id', 'last_message_at']);
        });

        Schema::create('marketplace_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('marketplace_conversations')->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 12);
            $table->text('text')->nullable();
            $table->json('listing_snapshot')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_mime', 40)->nullable();
            $table->unsignedInteger('photo_bytes')->nullable();
            $table->uuid('client_request_id')->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
            $table->unique(['conversation_id', 'sender_id', 'client_request_id'], 'message_sender_request_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_messages');
        Schema::dropIfExists('marketplace_conversations');
    }
};
