<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('visitors', 'visitors_hash_unique')) {
            Schema::table('visitors', fn(Blueprint $t) => $t->unique('hash'));
        }

        if (! Schema::hasIndex('visitor_events', 'visitor_events_event_uuid_unique')) {
            Schema::table('visitor_events', fn(Blueprint $t) => $t->unique('event_uuid'));
        }

        if (! Schema::hasIndex('visitor_events', 'visitor_events_visitor_id_created_at_index')) {
            Schema::table('visitor_events', fn(Blueprint $t) => $t->index(['visitor_id', 'created_at']));
        }

        if (! Schema::hasIndex('visitor_sessions', 'visitor_sessions_visitor_id_last_active_at_index')) {
            Schema::table('visitor_sessions', fn(Blueprint $t) => $t->index(['visitor_id', 'last_active_at']));
        }

        if (! Schema::hasIndex('page_views', 'page_views_visitor_id_url_hash_index')) {
            Schema::table('page_views', fn(Blueprint $t) => $t->index(['visitor_id', 'url_hash']));
        }
    }

    public function down(): void
    {
        // Intentionally empty: indexes are safe to keep.
    }
};