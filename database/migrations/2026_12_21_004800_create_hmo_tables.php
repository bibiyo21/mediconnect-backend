<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7A-1: the HMO tables of database-schema.md §12 (all but hmo_coverage_checks, which is Phase 7B) and the four proposed additions
 * hmo_redirects, hmo_submission_submitters, hmo_accreditation_documents, hmo_accreditation_events. Also adds the foreign keys that
 * appointments.hmo_membership_id and walkin_queue_entries.hmo_membership_id have waited for since Phases 5 and 6 (both always null so far).
 *
 * PostgreSQL enforces: a merged organization names where it went and only then; a verified organization, alias, plan benefit, membership or
 * acceptance names who verified it; a verified alias string points at one organization; one open submission per match key; a membership
 * names exactly one of an organization or a pending submission, and only a membership of a real organization can be verified; a duplicate
 * pair exists once and in one order; a merge and an accreditation event are never changed or deleted; online acceptance has no location
 * and in-person acceptance has one. No HMO organization is seeded here (architecture.md §11.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hmos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('canonical_name', 200);
            // Kept with its legal suffixes (§13.1); only match_key drops them.
            $table->string('legal_name', 255);
            $table->string('slug', 120)->unique();
            $table->string('normalized_name', 255);
            $table->string('match_key', 255);
            $table->string('organization_type', 10)->default('HMO');
            $table->char('country_code', 2)->default('PH');
            // Only ever copied from a source document; never invented (§12.2).
            $table->string('ic_license_number', 64)->nullable();
            $table->string('regulatory_status', 40)->default('UNKNOWN');
            $table->string('verification_status', 12)->default('UNVERIFIED');
            $table->text('source_reference')->nullable();
            $table->date('source_date')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('status', 10)->default('ACTIVE');
            $table->uuid('merged_into_hmo_id')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        // Self-references are added once the primary key exists.
        Schema::table('hmos', fn (Blueprint $table) => $table->foreign('merged_into_hmo_id')->references('id')->on('hmos')->restrictOnDelete());
        DB::statement("ALTER TABLE hmos ADD CONSTRAINT hmos_values_check CHECK (
            organization_type IN ('HMO', 'INSURER', 'TPA', 'OTHER')
            AND regulatory_status IN ('WITH_CERTIFICATE_OF_AUTHORITY', 'NOT_LISTED', 'UNKNOWN')
            AND verification_status IN ('UNVERIFIED', 'PENDING', 'VERIFIED', 'REJECTED')
            AND status IN ('ACTIVE', 'INACTIVE', 'MERGED')
            AND country_code ~ '^[A-Z]{2}$' AND slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'
            AND btrim(canonical_name) <> '' AND btrim(legal_name) <> '' AND normalized_name <> '' AND match_key <> '')");
        DB::statement("ALTER TABLE hmos ADD CONSTRAINT hmos_merge_check CHECK (
            (status = 'MERGED') = (merged_into_hmo_id IS NOT NULL) AND (merged_into_hmo_id IS NULL OR merged_into_hmo_id <> id)
            AND (status <> 'MERGED' OR NOT is_active))");
        DB::statement("ALTER TABLE hmos ADD CONSTRAINT hmos_verification_check CHECK (
            verification_status <> 'VERIFIED' OR (verified_at IS NOT NULL AND verified_by IS NOT NULL))");
        // Deliberately not unique: two legal entities may share a suffix-stripped key. An equal key raises a duplicate candidate instead.
        DB::statement("CREATE INDEX ix_hmo_match_key ON hmos (match_key) WHERE status <> 'MERGED'");
        DB::statement('CREATE INDEX ix_hmo_name_trgm ON hmos USING gin (normalized_name gin_trgm_ops)');
        DB::statement('CREATE INDEX ix_hmo_key_trgm ON hmos USING gin (match_key gin_trgm_ops)');
        DB::statement('CREATE INDEX ix_hmo_legal_trgm ON hmos USING gin (f_unaccent(lower(legal_name)) gin_trgm_ops)');
        DB::statement('CREATE INDEX ix_hmo_merged_into ON hmos (merged_into_hmo_id) WHERE merged_into_hmo_id IS NOT NULL');

        Schema::create('hmo_aliases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Null while a candidate alias (the §12.3 list) is linked to nothing.
            $table->foreignUuid('hmo_id')->nullable()->constrained('hmos')->restrictOnDelete();
            $table->string('alias_name', 200);
            $table->string('normalized_alias', 255);
            $table->string('alias_type', 20);
            $table->string('verification_status', 10)->default('PENDING');
            $table->text('source_reference')->nullable();
            $table->timestampsTz();
            $table->index('hmo_id');
        });
        DB::statement("ALTER TABLE hmo_aliases ADD CONSTRAINT hmo_aliases_values_check CHECK (
            alias_type IN ('BRAND', 'ABBREVIATION', 'LEGAL_VARIANT', 'COMMON_MISSPELLING', 'USER_SUBMITTED')
            AND verification_status IN ('PENDING', 'VERIFIED', 'REJECTED')
            AND btrim(alias_name) <> '' AND normalized_alias <> ''
            AND (verification_status <> 'VERIFIED' OR hmo_id IS NOT NULL))");
        // A verified alias string points at one organization only (§12.5).
        DB::statement("CREATE UNIQUE INDEX uq_verified_alias ON hmo_aliases (normalized_alias) WHERE verification_status = 'VERIFIED'");
        DB::statement('CREATE INDEX ix_alias_trgm ON hmo_aliases USING gin (normalized_alias gin_trgm_ops)');

        Schema::create('hmo_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->string('plan_name', 200);
            $table->string('plan_code', 64)->nullable();
            $table->string('plan_category', 12)->nullable();
            $table->string('coverage_type', 64)->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->integer('consultation_limit')->nullable();
            $table->text('copay_rule')->nullable();
            $table->boolean('loa_required')->nullable();
            $table->text('eligibility_notes')->nullable();
            $table->string('verification_status', 12)->default('UNVERIFIED');
            $table->text('source_reference')->nullable();
            $table->timestampsTz();
            $table->index('hmo_id');
        });
        DB::statement("ALTER TABLE hmo_plans ADD CONSTRAINT hmo_plans_values_check CHECK (
            (plan_category IS NULL OR plan_category IN ('CORPORATE', 'INDIVIDUAL'))
            AND verification_status IN ('UNVERIFIED', 'PENDING', 'VERIFIED', 'REJECTED')
            AND btrim(plan_name) <> '' AND (consultation_limit IS NULL OR consultation_limit >= 0)
            AND (effective_until IS NULL OR effective_from IS NULL OR effective_until >= effective_from))");
        DB::statement('CREATE UNIQUE INDEX uq_hmo_plan_code ON hmo_plans (hmo_id, plan_code) WHERE plan_code IS NOT NULL');

        Schema::create('hmo_plan_benefits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_plan_id')->constrained('hmo_plans')->restrictOnDelete();
            $table->string('benefit_type', 64);
            $table->text('description');
            // Money in minor units (D-18) with its currency; both or neither.
            $table->bigInteger('limit_amount')->nullable();
            $table->char('currency', 3)->nullable();
            $table->integer('limit_count')->nullable();
            // Benefits are stored only from a verified source (§12.6): the source and who verified it are required.
            $table->text('source_reference');
            $table->foreignUuid('verified_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('verified_at');
            $table->timestampsTz();
            $table->index('hmo_plan_id');
        });
        DB::statement("ALTER TABLE hmo_plan_benefits ADD CONSTRAINT hmo_plan_benefits_values_check CHECK (
            btrim(source_reference) <> '' AND btrim(benefit_type) <> ''
            AND (limit_amount IS NULL) = (currency IS NULL) AND (currency IS NULL OR currency ~ '^[A-Z]{3}$')
            AND (limit_amount IS NULL OR limit_amount >= 0) AND (limit_count IS NULL OR limit_count >= 0))");

        Schema::create('hmo_services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('hmo_plan_id')->nullable()->constrained('hmo_plans')->restrictOnDelete();
            $table->string('service_code', 64)->nullable();
            $table->string('service_name', 200);
            $table->string('consultation_type', 10)->nullable();
            $table->boolean('loa_required')->nullable();
            // Known only from a verified source.
            $table->text('source_reference');
            $table->timestampsTz();
            $table->index(['hmo_id', 'hmo_plan_id']);
        });
        DB::statement("ALTER TABLE hmo_services ADD CONSTRAINT hmo_services_values_check CHECK (
            (consultation_type IS NULL OR consultation_type IN ('ONLINE', 'IN_PERSON'))
            AND btrim(service_name) <> '' AND btrim(source_reference) <> '')");

        Schema::create('hmo_submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // The patient's original text, preserved as typed (§13.1).
            $table->string('submitted_name', 200);
            $table->string('normalized_name', 255);
            $table->string('match_key', 255);
            $table->foreignUuid('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 24)->default('PENDING_REVIEW');
            $table->foreignUuid('resolved_hmo_id')->nullable()->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->integer('submitter_count')->default(1);
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
            $table->index('resolved_hmo_id');
        });
        DB::statement("ALTER TABLE hmo_submissions ADD CONSTRAINT hmo_submissions_values_check CHECK (
            status IN ('PENDING_REVIEW', 'APPROVED_NEW', 'RESOLVED_TO_EXISTING', 'REJECTED', 'NEEDS_INFO')
            AND submitter_count >= 1 AND btrim(submitted_name) <> '' AND normalized_name <> '' AND match_key <> ''
            AND (status IN ('APPROVED_NEW', 'RESOLVED_TO_EXISTING')) = (resolved_hmo_id IS NOT NULL)
            AND (status = 'PENDING_REVIEW' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)))");
        // Scenario 7: a second submission of the same name collapses onto the open one (architecture.md §11.4).
        DB::statement("CREATE UNIQUE INDEX uq_open_submission_key ON hmo_submissions (match_key) WHERE status = 'PENDING_REVIEW'");

        Schema::create('hmo_submission_submitters', function (Blueprint $table) {
            $table->foreignUuid('hmo_submission_id')->constrained('hmo_submissions')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            // Each submitter's own text, kept when duplicates collapse.
            $table->string('original_input', 200);
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['hmo_submission_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('hmo_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // The member, who may be a dependent.
            $table->foreignUuid('patient_profile_id')->constrained('patient_profiles')->restrictOnDelete();
            $table->foreignUuid('hmo_id')->nullable()->constrained('hmos')->restrictOnDelete();
            // Set instead of hmo_id while the organization is pending review (§13.5).
            $table->foreignUuid('hmo_submission_id')->nullable()->constrained('hmo_submissions')->restrictOnDelete();
            $table->foreignUuid('hmo_plan_id')->nullable()->constrained('hmo_plans')->restrictOnDelete();
            // Application-encrypted (Laravel encrypted cast, base64 text) as payout_accounts; the schema's BYTEA is a deviation noted in the doc.
            $table->text('membership_number_encrypted');
            // Keyed HMAC of the normalized number (blind index, App\Shared\Services\Fingerprint).
            $table->char('membership_number_hash', 64);
            // Null when the number is too short to show any of it safely (MaskedIdentifier).
            $table->string('membership_number_last4', 4)->nullable();
            // The member's name as printed on the card, application-encrypted (Laravel encrypted cast) as walk-in guest_name_encrypted.
            $table->text('member_name_encrypted');
            $table->uuid('principal_member_id')->nullable();
            $table->string('relationship_to_principal', 10)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('verification_status', 12)->default('UNVERIFIED');
            $table->timestampTz('verified_at')->nullable();
            $table->timestampsTz();
            $table->index('patient_profile_id');
            $table->index('hmo_submission_id');
            $table->index('membership_number_hash');
        });
        Schema::table('hmo_memberships', fn (Blueprint $table) => $table->foreign('principal_member_id')->references('id')->on('hmo_memberships')->restrictOnDelete());
        DB::statement("ALTER TABLE hmo_memberships ADD CONSTRAINT hmo_memberships_values_check CHECK (
            ((hmo_id IS NULL) <> (hmo_submission_id IS NULL))
            AND verification_status IN ('UNVERIFIED', 'PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED')
            AND membership_number_hash ~ '^[0-9a-f]{64}$'
            AND (membership_number_last4 IS NULL OR membership_number_last4 ~ '^[A-Z0-9]{4}$')
            AND member_name_encrypted <> ''
            AND (relationship_to_principal IS NULL OR relationship_to_principal IN ('SELF', 'SPOUSE', 'CHILD', 'PARENT', 'OTHER'))
            AND (principal_member_id IS NULL OR (principal_member_id <> id AND relationship_to_principal IN ('SPOUSE', 'CHILD', 'PARENT', 'OTHER')))
            AND (valid_until IS NULL OR valid_from IS NULL OR valid_until >= valid_from))");
        // A membership of an organization still pending review is never verified (§13.5: never shown as accredited).
        DB::statement("ALTER TABLE hmo_memberships ADD CONSTRAINT hmo_memberships_verification_check CHECK (
            verification_status <> 'VERIFIED' OR (verified_at IS NOT NULL AND hmo_id IS NOT NULL))");
        DB::statement('CREATE UNIQUE INDEX uq_membership ON hmo_memberships (patient_profile_id, hmo_id, membership_number_hash) WHERE hmo_id IS NOT NULL');
        DB::statement('CREATE INDEX ix_membership_hmo ON hmo_memberships (hmo_id) WHERE hmo_id IS NOT NULL');
        // Target of the composite keys below: a booking or queue entry may name only a membership of its own patient.
        DB::statement('ALTER TABLE hmo_memberships ADD CONSTRAINT uq_membership_patient UNIQUE (id, patient_profile_id)');

        Schema::create('hmo_duplicate_candidates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('candidate_hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->decimal('similarity_score', 4, 3);
            $table->string('match_reason', 64);
            $table->string('relationship_type', 20)->default('UNKNOWN');
            $table->string('review_status', 10)->default('OPEN');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            // A pair exists once (architecture.md §11.5); a NOT_DUPLICATE decision is remembered on it.
            $table->unique(['source_hmo_id', 'candidate_hmo_id']);
            $table->index('candidate_hmo_id');
            $table->index(['review_status', 'created_at']);
        });
        DB::statement("ALTER TABLE hmo_duplicate_candidates ADD CONSTRAINT hmo_duplicate_candidates_values_check CHECK (
            source_hmo_id < candidate_hmo_id AND similarity_score BETWEEN 0 AND 1
            AND relationship_type IN ('SAME_ORGANIZATION', 'RELATED_BRAND', 'POSSIBLE_ALIAS', 'NOT_DUPLICATE', 'UNKNOWN')
            AND review_status IN ('OPEN', 'RESOLVED', 'DISMISSED')
            AND (review_status = 'OPEN' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)))");

        Schema::create('hmo_merge_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('destination_hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('merged_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->jsonb('moved_counts');
            $table->jsonb('source_snapshot');
            $table->timestampTz('merged_at')->useCurrent();
            $table->index('source_hmo_id');
            $table->index('destination_hmo_id');
        });
        DB::statement("ALTER TABLE hmo_merge_history ADD CONSTRAINT hmo_merge_history_values_check CHECK (
            source_hmo_id <> destination_hmo_id AND btrim(reason) <> '')");
        DB::statement('CREATE TRIGGER hmo_merge_history_append_only BEFORE UPDATE OR DELETE ON hmo_merge_history FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $this->revoke('hmo_merge_history', 'UPDATE, DELETE, TRUNCATE');

        Schema::create('hmo_redirects', function (Blueprint $table) {
            // An old organization id resolves to where it went; chains are flattened on each merge, so new_hmo_id may change.
            $table->foreignUuid('old_hmo_id')->primary()->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('new_hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->foreignUuid('hmo_merge_history_id')->constrained('hmo_merge_history')->restrictOnDelete();
            $table->timestampsTz();
            $table->index('new_hmo_id');
        });
        DB::statement('ALTER TABLE hmo_redirects ADD CONSTRAINT hmo_redirects_values_check CHECK (old_hmo_id <> new_hmo_id)');
        $this->revoke('hmo_redirects', 'DELETE, TRUNCATE');

        Schema::create('hmo_data_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 200);
            $table->string('source_type', 20);
            $table->text('url')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_authoritative')->default(false);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE hmo_data_sources ADD CONSTRAINT hmo_data_sources_values_check CHECK (
            source_type IN ('REGULATOR_REGISTER', 'PROVIDER_FEED', 'MANUAL') AND btrim(name) <> '')");

        Schema::create('hmo_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_data_source_id')->constrained('hmo_data_sources')->restrictOnDelete();
            $table->timestampTz('retrieved_at');
            // As stated by the source, never assumed (§12.2).
            $table->date('source_publication_date')->nullable();
            $table->text('raw_file_path');
            $table->char('raw_file_sha256', 64);
            $table->string('parser_version', 32);
            $table->string('status', 20)->default('FETCHED');
            $table->jsonb('counts')->nullable();
            $table->foreignUuid('started_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('applied_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('applied_at')->nullable();
            $table->timestampsTz();
            $table->index(['hmo_data_source_id', 'retrieved_at']);
        });
        DB::statement("ALTER TABLE hmo_import_batches ADD CONSTRAINT hmo_import_batches_values_check CHECK (
            status IN ('FETCHED', 'PARSED', 'NEEDS_MANUAL_ENTRY', 'IN_REVIEW', 'APPLIED', 'ABANDONED')
            AND raw_file_sha256 ~ '^[0-9a-f]{64}$'
            AND (status <> 'APPLIED' OR (applied_by IS NOT NULL AND applied_at IS NOT NULL)))");
        // The same file applied twice from one source is a duplicate import (architecture.md §11.1).
        DB::statement("CREATE UNIQUE INDEX uq_applied_import_file ON hmo_import_batches (hmo_data_source_id, raw_file_sha256) WHERE status = 'APPLIED'");

        Schema::create('hmo_import_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_import_batch_id')->constrained('hmo_import_batches')->restrictOnDelete();
            // Null only for a REMOVED row: an existing organization absent from the file has no row in it.
            $table->integer('row_number')->nullable();
            $table->jsonb('raw_data')->nullable();
            $table->string('parsed_name', 255)->nullable();
            $table->string('parsed_legal_name', 255)->nullable();
            // Only what the source states; empty stays empty (§12.2).
            $table->string('parsed_license_number', 64)->nullable();
            $table->string('normalized_name', 255)->nullable();
            $table->string('match_key', 255)->nullable();
            $table->jsonb('validation_errors')->nullable();
            $table->string('diff_type', 10)->nullable();
            $table->foreignUuid('matched_hmo_id')->nullable()->constrained('hmos')->restrictOnDelete();
            $table->string('review_decision', 10)->default('PENDING');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->foreignUuid('applied_hmo_id')->nullable()->constrained('hmos')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['hmo_import_batch_id', 'row_number']);
            $table->index(['hmo_import_batch_id', 'review_decision']);
        });
        DB::statement("ALTER TABLE hmo_import_records ADD CONSTRAINT hmo_import_records_values_check CHECK (
            (diff_type IS NULL OR diff_type IN ('NEW', 'CHANGED', 'UNCHANGED', 'REMOVED'))
            AND review_decision IN ('PENDING', 'APPROVE', 'REJECT', 'DEFER')
            AND (row_number IS NULL OR row_number >= 1)
            AND (row_number IS NOT NULL OR (diff_type = 'REMOVED' AND matched_hmo_id IS NOT NULL))
            AND (review_decision = 'PENDING' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)))");

        // Accreditation module (architecture.md §5, module 18).
        Schema::create('hmo_doctor_acceptance', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('doctor_profile_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->foreignUuid('hmo_id')->constrained('hmos')->restrictOnDelete();
            // Null means every plan of the organization.
            $table->foreignUuid('hmo_plan_id')->nullable()->constrained('hmo_plans')->restrictOnDelete();
            // Null means online; acceptance at one location never implies another (§12.8).
            $table->foreignUuid('clinic_location_id')->nullable()->constrained('clinic_locations')->restrictOnDelete();
            $table->string('consultation_type', 10);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('verification_status', 14)->default('SELF_REPORTED');
            $table->boolean('loa_required')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampsTz();
            $table->index(['hmo_id', 'verification_status']);
            $table->index('clinic_location_id');
        });
        DB::statement("ALTER TABLE hmo_doctor_acceptance ADD CONSTRAINT hmo_doctor_acceptance_values_check CHECK (
            consultation_type IN ('ONLINE', 'IN_PERSON')
            AND (consultation_type = 'ONLINE') = (clinic_location_id IS NULL)
            AND verification_status IN ('SELF_REPORTED', 'PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED')
            AND (effective_until IS NULL OR effective_until >= effective_from)
            AND (verification_status <> 'VERIFIED' OR (verified_by IS NOT NULL AND verified_at IS NOT NULL)))");
        DB::statement('ALTER TABLE hmo_doctor_acceptance ADD CONSTRAINT uq_hmo_doctor_acceptance UNIQUE NULLS NOT DISTINCT
            (doctor_profile_id, hmo_id, hmo_plan_id, clinic_location_id, consultation_type, effective_from)');

        Schema::create('hmo_clinic_accreditations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('clinic_location_id')->constrained('clinic_locations')->restrictOnDelete();
            $table->foreignUuid('hmo_id')->constrained('hmos')->restrictOnDelete();
            $table->string('accreditation_reference', 100)->nullable();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('verification_status', 12)->default('PENDING');
            $table->timestampsTz();
            $table->index(['clinic_location_id', 'hmo_id']);
            $table->index('hmo_id');
        });
        DB::statement("ALTER TABLE hmo_clinic_accreditations ADD CONSTRAINT hmo_clinic_accreditations_values_check CHECK (
            verification_status IN ('PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED')
            AND (effective_until IS NULL OR effective_until >= effective_from))");

        Schema::create('hmo_accreditation_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_clinic_accreditation_id')->constrained('hmo_clinic_accreditations')->restrictOnDelete();
            // Private storage path; never a public URL.
            $table->text('file_path');
            $table->string('document_type', 40);
            $table->string('scan_status', 20)->default('PENDING_SCAN');
            $table->foreignUuid('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampsTz();
            $table->index('hmo_clinic_accreditation_id');
        });
        DB::statement("ALTER TABLE hmo_accreditation_documents ADD CONSTRAINT hmo_accreditation_documents_values_check CHECK (
            scan_status IN ('PENDING_SCAN', 'CLEAN', 'QUARANTINED', 'SCAN_FAILED')
            AND btrim(document_type) <> '' AND (approved_by IS NULL) = (approved_at IS NULL)
            AND (approved_by IS NULL OR scan_status = 'CLEAN'))");

        // Approval history of a clinic accreditation (§12.9), shaped as doctor_verification_events.
        Schema::create('hmo_accreditation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('hmo_clinic_accreditation_id')->constrained('hmo_clinic_accreditations')->restrictOnDelete();
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->index(['hmo_clinic_accreditation_id', 'occurred_at']);
        });
        DB::statement("ALTER TABLE hmo_accreditation_events ADD CONSTRAINT hmo_accreditation_events_values_check CHECK (
            to_status IN ('PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED')
            AND (from_status IS NULL OR from_status IN ('PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED')))");
        DB::statement('CREATE TRIGGER hmo_accreditation_events_append_only BEFORE UPDATE OR DELETE ON hmo_accreditation_events FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $this->revoke('hmo_accreditation_events', 'UPDATE, DELETE, TRUNCATE');

        // The keys promised since Phases 5 and 6 (database-schema.md §6): both columns are null in every row so far. Composite with the
        // patient, so one patient can never be booked or queued against another patient's membership (an IDOR the database itself refuses).
        DB::statement('ALTER TABLE appointments ADD CONSTRAINT appointments_hmo_membership_patient_fk FOREIGN KEY (hmo_membership_id, patient_profile_id)
            REFERENCES hmo_memberships (id, patient_profile_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE walkin_queue_entries ADD CONSTRAINT walkin_queue_entries_hmo_membership_patient_fk FOREIGN KEY (hmo_membership_id, patient_profile_id)
            REFERENCES hmo_memberships (id, patient_profile_id) ON DELETE RESTRICT');
        // A guest entry has no patient, and MATCH SIMPLE skips a key with a null column: a guest never names a membership.
        DB::statement('ALTER TABLE walkin_queue_entries ADD CONSTRAINT walkin_queue_entries_hmo_membership_patient_check CHECK (hmo_membership_id IS NULL OR patient_profile_id IS NOT NULL)');
    }

    /**
     * Development only. Refuses once any membership, submission, merge, accreditation document or accreditation event exists: they hold
     * encrypted member data, patient-typed text linked to a user, or audit records (DROP bypasses the append-only trigger). Never roll this
     * back on a database that holds real HMO data; restore from a backup instead.
     */
    public function down(): void
    {
        foreach (['hmo_memberships', 'hmo_submissions', 'hmo_merge_history', 'hmo_accreditation_documents', 'hmo_accreditation_events'] as $guarded) {
            if (Schema::hasTable($guarded) && DB::table($guarded)->exists()) {
                throw new RuntimeException("Refusing to roll back: {$guarded} holds rows.");
            }
        }
        DB::statement('ALTER TABLE walkin_queue_entries DROP CONSTRAINT IF EXISTS walkin_queue_entries_hmo_membership_patient_check');
        DB::statement('ALTER TABLE walkin_queue_entries DROP CONSTRAINT IF EXISTS walkin_queue_entries_hmo_membership_patient_fk');
        DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_hmo_membership_patient_fk');
        foreach ([
            'hmo_accreditation_events', 'hmo_accreditation_documents', 'hmo_clinic_accreditations', 'hmo_doctor_acceptance',
            'hmo_import_records', 'hmo_import_batches', 'hmo_data_sources', 'hmo_redirects', 'hmo_merge_history',
            'hmo_duplicate_candidates', 'hmo_memberships', 'hmo_submission_submitters', 'hmo_submissions', 'hmo_services',
            'hmo_plan_benefits', 'hmo_plans', 'hmo_aliases', 'hmos',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function revoke(string $table, string $privileges): void
    {
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement("REVOKE {$privileges} ON {$table} FROM \"".str_replace('"', '""', $appRole).'"');
        }
    }
};
