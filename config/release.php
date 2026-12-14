<?php

use Illuminate\Support\Env;

// An explicitly supplied coordinator pair owns release identity, even when incomplete.
$environment = Env::getRepository();
$coordinator = $environment->get('APP_BRANCH') !== null || $environment->get('APP_REVISION') !== null;

$branch = env($coordinator ? 'APP_BRANCH' : 'APP_RELEASE_BRANCH');
$revision = env($coordinator ? 'APP_REVISION' : 'APP_RELEASE_REVISION');
$production = env('APP_ENV', 'production') === 'production';
$path = base_path('.tg-release.json');
if ($production && (is_link($path) || file_exists($path))) {
    $json = ! is_link($path) && is_file($path) ? @file_get_contents($path) : false;
    $identity = is_string($json) ? json_decode($json) : null;

    // The two allowed keys and values contain no colons. Count separators before decoded duplicates can pass.
    $valid = is_object($identity) && substr_count($json, ':') === 2
        && ($identity->branch ?? null) === 'main' && is_string($identity->revision ?? null)
        && preg_match('/\A(?!0{40}\z)[0-9a-f]{40}\z/', $identity->revision);
    $branch = $valid ? $identity->branch : null;
    $revision = $valid ? $identity->revision : null;
}

return [
    'repository' => 'tabletopgaymers/signup',
    'indicator' => env('APP_RELEASE_INDICATOR', true),
    'branch' => $branch,
    'revision' => $revision,
    'preparation_id' => $production ? null : $environment->get('APP_PREPARATION_ID'),
];
