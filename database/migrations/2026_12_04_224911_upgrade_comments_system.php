<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->uuid('root_id')->nullable()->after('parent_id');
            $table->timestamp('edited_at')->nullable();
            $table->index(['commentable_type', 'commentable_id', 'parent_id', 'created_at'], 'comments_thread_idx');
            $table->index('root_id');
        });

        Schema::create('comment_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('comment_id')->constrained('comments')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // like | dislike
            $table->timestamps();

            $table->unique(['comment_id', 'user_id']);
            $table->index(['comment_id', 'type']);
        });

        // Purono reply gulor root_id backfill
        $rows = DB::table('comments')->whereNotNull('parent_id')->orderBy('depth')->get(['id', 'parent_id']);
        foreach ($rows as $row) {
            $parentRoot = DB::table('comments')->where('id', $row->parent_id)->value('root_id');
            DB::table('comments')->where('id', $row->id)->update(['root_id' => $parentRoot ?? $row->parent_id]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_reactions');
        Schema::table('comments', function (Blueprint $table) {
            $table->dropIndex('comments_thread_idx');
            $table->dropIndex(['root_id']);
            $table->dropColumn(['root_id', 'edited_at']);
        });
    }
};