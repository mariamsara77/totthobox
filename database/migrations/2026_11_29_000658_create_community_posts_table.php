<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['question', 'article'])->index();
            $table->string('title', 255);
            $table->string('slug')->unique();
            $table->longText('body');
            $table->string('excerpt', 500)->nullable();
            $table->string('category_slug', 100)->nullable()->index();
            $table->json('tags')->nullable();
            $table->enum('status', ['draft', 'pending', 'published', 'rejected'])->default('published');
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_solved')->default(false); // মূলত question-এর জন্য
            $table->unsignedBigInteger('accepted_answer_id')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->integer('votes_count')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->unsignedSmallInteger('reading_time_minutes')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // ফিড, ফিল্টার ও সর্টিং ইনডেক্স
            $table->index(['status', 'type', 'published_at'], 'cp_status_type_pub_idx');
            $table->index(['status', 'votes_count', 'published_at'], 'cp_status_votes_pub_idx');
            $table->index(['category_slug', 'status', 'published_at'], 'cp_cat_status_pub_idx');
            $table->index(['user_id', 'status', 'created_at'], 'cp_user_status_created_idx');
            $table->index('deleted_at', 'cp_deleted_at_idx');

            // ফুল-টেক্সট সার্চ ইনডেক্স (MySQL / MariaDB)
            $table->fullText(['title', 'body'], 'cp_title_body_fulltext');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_posts');
    }
};