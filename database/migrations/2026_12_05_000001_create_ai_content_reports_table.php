<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_content_reports', function (Blueprint $t) {
            $t->id();
            $t->string('reportable_type');
            $t->string('reportable_id', 64);   // uuid/int duita-i cholbe
            $t->string('title')->nullable();
            $t->unsignedTinyInteger('score')->nullable()->index();
            $t->string('verdict', 16)->default('human')->index(); // human|mixed|ai|too_short
            $t->string('language', 8)->nullable();
            $t->unsignedInteger('word_count')->default(0);
            $t->char('content_hash', 64)->nullable();
            $t->json('layers')->nullable();
            $t->boolean('is_whitelisted')->default(false);
            $t->json('previous_state')->nullable();
            $t->timestamp('actioned_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->unsignedInteger('scan_count')->default(0);
            $t->timestamp('scanned_at')->nullable();
            $t->timestamps();

            $t->unique(['reportable_type', 'reportable_id'], 'ai_reports_unique_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_content_reports');
    }
};