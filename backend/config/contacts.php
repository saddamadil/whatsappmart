<?php

return [
    // Region used to read numbers written without a country code (e.g. "0612 345 678").
    // ISO-3166 alpha-2. An import can override it per file.
    'default_region' => strtoupper((string) env('CONTACTS_DEFAULT_REGION', 'US')),

    // Rows processed per database transaction during imports, and rows per queued job run
    // (a job re-queues itself after this many rows, so no single job hits the worker timeout).
    'import_chunk_size' => (int) env('CONTACTS_IMPORT_CHUNK', 1000),
    'import_rows_per_job' => (int) env('CONTACTS_IMPORT_ROWS_PER_JOB', 25000),
    'import_max_upload_kb' => 51200,

    // Contact fields an import column can be mapped to. Consent is deliberately absent:
    // an import never creates consent (spec sections 6 and 7).
    'importable_fields' => ['phone_e164', 'name', 'email', 'company', 'industry', 'product_interest', 'city', 'state', 'country', 'source', 'tags'],
];
