<?php

return [
    'deletion_cooling_off_days' => (int) env('PRIVACY_DELETION_COOLING_OFF_DAYS', 30),
    'financial_record_retention_years' => (int) env('PRIVACY_FINANCIAL_RETENTION_YEARS', 7),
    // Login records hold the email, IP address and browser; keep them only for security review.
    'login_event_retention_days' => (int) env('PRIVACY_LOGIN_EVENT_RETENTION_DAYS', 180),
    'policy_version' => env('PRIVACY_POLICY_VERSION', '2026-08'),
];
