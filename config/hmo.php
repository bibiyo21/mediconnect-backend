<?php

/*
 * HMO matching and review (Phase 7A-3, specification §13.4). The three bands are the specification's starting values. They were checked
 * against the labelled set in tests/Fixtures/Hmo/labelled-names.json (HmoMatchingThresholdsTest): no pair of different organizations
 * reaches the strong band, and the misspelling pair reaches the possible band. Keep that test green when changing a number.
 */
return [
    'match' => [
        // Trigram similarity of the normalized names (pg_trgm).
        'strong' => 0.90,
        'possible' => 0.75,
        'weak' => 0.50,
        // Candidates returned to a patient.
        'max_candidates' => 5,
    ],

    'limits' => [
        'match_per_minute' => 30,
        'submit_per_minute' => 10,
        'read_per_minute' => 60,
        'admin_write_per_minute' => 30,
        // Per account, so one person cannot flood the review queue: open submissions held at once, and new ones in 24 hours.
        'open_submissions' => 5,
        'submissions_per_day' => 10,
        // Per doctor (HMO acceptance, whoever submits it): rows awaiting review at once, and new rows in 24 hours.
        'open_acceptances' => 30,
        'acceptances_per_day' => 50,
        // Per clinic location (HMO accreditation): rows awaiting review at once, and new rows in 24 hours.
        'open_accreditations' => 30,
        'accreditations_per_day' => 50,
        // Live (not removed) cards one patient profile may hold.
        'memberships_per_patient' => 20,
        'coverage_list_per_page' => 50,
        // Upcoming HMO appointments at once: each holds a doctor's time without payment.
        'upcoming_per_patient' => 3,
        'upcoming_per_account' => 5,
    ],

    // The wording a patient agrees to before paying for a visit the HMO did not cover (§15). Stored with each consent.
    'self_pay_consent_version' => '2026-12',

    // Official register import (§12.2). The operator's official file is not published as CSV, so this template is ours:
    // `columns` is the only place that maps a CSV header to a field. `legal_name` is required; an empty value stays empty.
    'import' => [
        'columns' => [
            'legal_name' => 'legal_name',
            'trade_name' => 'trade_name',
            'license_number' => 'certificate_of_authority_no',
        ],
        'parser_version' => '1',
        'max_kilobytes' => 512,
        'max_rows' => 1000,
        'source' => [
            'name' => 'Insurance Commission: HMOs with Certificate of Authority',
            'url' => 'https://site.insurance.gov.ph/health-maintenance-organizations/',
        ],
    ],

    // A merge waits this long for a competing merge or review before answering 409 (the same Idempotency-Key may be retried).
    'lock_timeout_ms' => 3000,
];
