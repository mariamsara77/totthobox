<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_post_id')
                ->constrained('community_posts')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('community_answers')
                ->cascadeOnDelete();
            $table->longText('body');
            $table->boolean('is_accepted')->default(false);
            $table->integer('votes_count')->default(0);
            $table->enum('status', ['published', 'hidden'])->default('published');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['community_post_id', 'status', 'is_accepted', 'votes_count'], 'ca_post_status_acc_votes_idx');
            $table->index(['user_id', 'created_at'], 'ca_user_created_idx');
            $table->index('parent_id', 'ca_parent_idx');
            $table->fullText('body', 'ca_body_fulltext');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_answers');
    }
};