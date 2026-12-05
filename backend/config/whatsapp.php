<?php

/*
 * Meta WhatsApp Cloud API settings (used from build phase 3).
 * The access token is NOT configured here: it is entered in the dashboard and stored encrypted
 * in whatsapp_credentials.
 */
return [
    // Set to the current version listed at developers.facebook.com/docs/graph-api/changelog.
    // Deliberately no default: an outdated hard-coded version would fail silently later.
    'graph_version' => env('WHATSAPP_GRAPH_VERSION'),
    'graph_base_url' => env('WHATSAPP_GRAPH_BASE_URL', 'https://graph.facebook.com'),

    'app_id' => env('META_APP_ID'),
    'app_secret' => env('META_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    // Development and tests: route all Graph calls to a mock transport. Never sends real messages.
    'http_fake' => (bool) env('WHATSAPP_HTTP_FAKE', false),

    // Meta does not deliver MARKETING templates to +1 (United States) recipients
    // (paused since 1 April 2025; still in Meta's documentation as of November 2026).
    // When true, campaign validation excludes those recipients for marketing templates.
    'exclude_us_marketing' => (bool) env('WHATSAPP_EXCLUDE_US_MARKETING', true),

    // Messages-per-second ceiling applied when an account has no explicit throughput set.
    'default_throughput_mps' => (int) env('WHATSAPP_DEFAULT_MPS', 20),

    // Inbound keywords that opt a contact out immediately (case-insensitive, whole message).
    'opt_out_keywords' => ['STOP', 'UNSUBSCRIBE', 'STOP ALL', 'CANCEL', 'OPT OUT', 'OPTOUT', 'END', 'QUIT'],
];
