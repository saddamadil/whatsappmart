<?php

return [
    // Where alerts go when a health check starts failing or recovers. Leave empty to only show them in Settings.
    'alert_email' => env('ALERT_EMAIL'),
    // Optional chat webhook (Slack incoming webhook, Discord webhook or Google Chat space webhook URL).
    'alert_webhook_url' => env('ALERT_WEBHOOK_URL'),
];
