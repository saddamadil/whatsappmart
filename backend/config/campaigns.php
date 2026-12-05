<?php

return [
    // Recipients handed to the send queue per batch.
    'batch_size' => (int) env('CAMPAIGN_BATCH_SIZE', 1000),

    // Contacts copied per INSERT ... SELECT when the audience is snapshotted.
    'snapshot_chunk' => (int) env('CAMPAIGN_SNAPSHOT_CHUNK', 5000),

    // Temporary Meta errors (rate limits, 5xx) are retried on the message-retry queue with
    // exponential backoff and jitter: base * 2^(attempt-1), capped, plus up to 30% random.
    'max_attempts' => (int) env('CAMPAIGN_MAX_ATTEMPTS', 5),
    'retry_base_seconds' => (int) env('CAMPAIGN_RETRY_BASE_SECONDS', 15),
    'retry_max_seconds' => (int) env('CAMPAIGN_RETRY_MAX_SECONDS', 900),

    // A recipient stuck in "sending" this long (worker killed mid-request) is marked failed,
    // never re-sent, because Meta may already have accepted it.
    'stale_sending_minutes' => (int) env('CAMPAIGN_STALE_SENDING_MINUTES', 10),

    // Optional price per delivered message, used only for the estimate on the review step.
    // Meta's rates depend on the recipient's country and the template category and change over time:
    // copy them from https://developers.facebook.com/docs/whatsapp/pricing into these settings.
    'pricing' => [
        'currency' => env('WHATSAPP_PRICE_CURRENCY', 'USD'),
        'MARKETING' => env('WHATSAPP_PRICE_MARKETING'),
        'UTILITY' => env('WHATSAPP_PRICE_UTILITY'),
        'AUTHENTICATION' => env('WHATSAPP_PRICE_AUTHENTICATION'),
        // Per-country overrides, e.g. {"MARKETING":{"IN":0.0107,"AE":0.0384}}
        'by_country' => json_decode((string) env('WHATSAPP_PRICE_BY_COUNTRY', '{}'), true) ?: [],
    ],
];
