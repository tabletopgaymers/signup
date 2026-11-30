<?php

return [
    // WinnerMail validates the SMTP capture endpoint before enabling notifications.
    'transport' => env('WINNER_MAIL_TRANSPORT', in_array(env('APP_ENV'), ['local', 'development'], true) && env('MAIL_MAILER') === 'smtp' ? 'smtp' : 'disabled'),
    'queue' => env('WINNER_MAIL_QUEUE', 'winner-notifications'),
    'graph' => [
        'mailbox' => env('WINNER_GRAPH_MAILBOX'),
        'tenant_id' => env('WINNER_GRAPH_TENANT_ID'),
        'client_id' => env('WINNER_GRAPH_CLIENT_ID'),
        'client_secret' => env('WINNER_GRAPH_CLIENT_SECRET'),
        'test_recipient' => env('WINNER_GRAPH_TEST_RECIPIENT'),
    ],
];
