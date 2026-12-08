<?php

use Illuminate\Support\Env;

// An explicitly supplied coordinator pair owns release identity, even when incomplete.
$environment = Env::getRepository();
$coordinator = $environment->get('APP_BRANCH') !== null || $environment->get('APP_REVISION') !== null;

return [
    'repository' => 'tabletopgaymers/signup',
    'indicator' => env('APP_RELEASE_INDICATOR', true),
    'branch' => env($coordinator ? 'APP_BRANCH' : 'APP_RELEASE_BRANCH'),
    'revision' => env($coordinator ? 'APP_REVISION' : 'APP_RELEASE_REVISION'),
    'preparation_id' => $environment->get('APP_PREPARATION_ID'),
];
