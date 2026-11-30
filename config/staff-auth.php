<?php

return [
    // Non-production servers can opt in for rehearsals; production cannot opt out.
    'require_mfa' => env('APP_ENV', 'production') === 'production' || (bool) env('STAFF_MFA_REQUIRED', false),
    'session_seconds' => 4 * 60 * 60,
];
