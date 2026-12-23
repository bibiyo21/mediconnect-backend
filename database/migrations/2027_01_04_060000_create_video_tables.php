<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Video rooms, participants, sessions, quality samples and provider events (increment 8-1, database-schema.md). Additive. No token is
 * ever stored. `consultations.video_room_id`, a plain id until now, must point at the room of that same consultation; only an online
 * consultation has one, so walk-ins are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('consultation_id')->unique()->constrained('consultations')->restrictOnDelete();
            $table->string('provider', 20);
            $table->string('provider_room_id', 100);
            $table->string('status', 8)->default('CREATED');
            $table->boolean('recording_enabled')->default(false);
            $table->timestampTz('opens_at');
            $table->timestampTz('closes_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();
            $table->unique(['provider', 'provider_room_id']);
            // The target of the consultation's link back.
            $table->unique(['id', 'consultation_id']);
        });
        // D-46: no recording at launch. Turning it on needs consent and a retention rule, and a migration that drops this line.
        DB::statement("ALTER TABLE video_rooms ADD CONSTRAINT video_rooms_values_check CHECK (
            status IN ('CREATED', 'OPEN', 'ENDED') AND NOT recording_enabled AND closes_at > opens_at
            AND (status = 'ENDED') = (ended_at IS NOT NULL))");
        DB::statement('ALTER TABLE consultations ADD CONSTRAINT consultations_video_room_foreign FOREIGN KEY (video_room_id, id) REFERENCES video_rooms (id, consultation_id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE consultations ADD CONSTRAINT consultations_video_check CHECK (video_room_id IS NULL OR consultation_type = 'ONLINE')");

        Schema::create('video_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('video_room_id')->constrained('video_rooms')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('role', 10);
            $table->timestampTz('admitted_at')->nullable();
            $table->integer('token_issued_count')->default(0);
            $table->timestampTz('last_token_expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->unique(['video_room_id', 'user_id']);
        });
        // D-46: only the doctor and the patient or guardian join.
        DB::statement("ALTER TABLE video_participants ADD CONSTRAINT video_participants_values_check CHECK (role IN ('DOCTOR', 'PATIENT', 'GUARDIAN') AND token_issued_count >= 0)");

        Schema::create('video_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('video_room_id')->constrained('video_rooms')->restrictOnDelete();
            $table->string('provider_session_id', 100);
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->integer('reconnection_count')->default(0);
            $table->timestampsTz();
            $table->unique(['video_room_id', 'provider_session_id']);
        });
        DB::statement('ALTER TABLE video_sessions ADD CONSTRAINT video_sessions_values_check CHECK (reconnection_count >= 0 AND (ended_at IS NULL OR ended_at >= started_at))');

        Schema::create('video_quality_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('video_session_id')->constrained('video_sessions')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('quality_profile', 10);
            $table->integer('rtt_ms')->nullable();
            $table->decimal('packet_loss_pct', 5, 2)->nullable();
            $table->integer('bitrate_kbps')->nullable();
            $table->timestampTz('sampled_at');
            $table->index(['video_session_id', 'sampled_at']);
        });
        DB::statement("ALTER TABLE video_quality_samples ADD CONSTRAINT video_quality_samples_values_check CHECK (
            quality_profile IN ('EXCELLENT', 'GOOD', 'POOR', 'VERY_POOR') AND (rtt_ms IS NULL OR rtt_ms >= 0)
            AND (packet_loss_pct IS NULL OR packet_loss_pct BETWEEN 0 AND 100) AND (bitrate_kbps IS NULL OR bitrate_kbps >= 0))");

        Schema::create('video_webhooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 20);
            $table->string('provider_event_id', 100)->nullable();
            $table->string('event_type', 60)->nullable();
            $table->boolean('signature_valid');
            $table->jsonb('payload');
            $table->timestampTz('received_at')->useCurrent();
            $table->string('processing_status', 10)->default('RECEIVED');
            $table->timestampTz('processed_at')->nullable();
            $table->string('processing_error')->nullable();
            $table->foreignUuid('video_room_id')->nullable()->constrained('video_rooms')->restrictOnDelete();
            $table->index('video_room_id');
        });
        DB::statement("ALTER TABLE video_webhooks ADD CONSTRAINT video_webhooks_values_check CHECK (
            processing_status IN ('RECEIVED', 'PROCESSED', 'IGNORED', 'FAILED') AND (NOT signature_valid OR provider_event_id IS NOT NULL))");
        // Only verified deliveries take the key, as for payment webhooks.
        DB::statement('CREATE UNIQUE INDEX uq_video_webhooks_event ON video_webhooks (provider, provider_event_id) WHERE signature_valid');
        DB::statement("CREATE INDEX ix_video_webhooks_unprocessed ON video_webhooks (received_at) WHERE signature_valid AND processing_status IN ('RECEIVED', 'FAILED')");
        DB::statement('CREATE TRIGGER video_webhooks_append_only BEFORE UPDATE OF id, provider, provider_event_id, event_type, signature_valid, payload, received_at OR DELETE
            ON video_webhooks FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE DELETE, TRUNCATE ON video_webhooks FROM "'.str_replace('"', '""', $appRole).'"');
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE consultations DROP CONSTRAINT IF EXISTS consultations_video_check');
        DB::statement('ALTER TABLE consultations DROP CONSTRAINT IF EXISTS consultations_video_room_foreign');
        foreach (['video_webhooks', 'video_quality_samples', 'video_sessions', 'video_participants', 'video_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
