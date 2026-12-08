<?php

return [
    'repository' => 'tabletopgaymers/signup',
    'indicator' => env('APP_RELEASE_INDICATOR', true),
    'branch' => env('APP_RELEASE_BRANCH') ?: env('APP_BRANCH'),
    'revision' => env('APP_RELEASE_REVISION') ?: env('APP_REVISION'),
];
