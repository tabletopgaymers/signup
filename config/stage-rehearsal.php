<?php

return [
    'capture_enabled' => env('SIGNUP_STAGE_CAPTURE_ENABLED', false),
    'run' => env('SIGNUP_STAGE_REHEARSAL_RUN'),
    'reservation' => env('SIGNUP_STAGE_REHEARSAL_RESERVATION'),
    'capture_event_ids' => env('SIGNUP_STAGE_CAPTURE_EVENT_IDS', ''),
    'capture_browser_attempts' => env('SIGNUP_STAGE_CAPTURE_BROWSER_ATTEMPTS', ''),
    'browser_turnstile_bypass' => env('SIGNUP_STAGE_BROWSER_TURNSTILE_BYPASS', false),
];
