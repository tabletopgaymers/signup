<?php

return [
    // Herd already selects its local SMTP capture with MAIL_MAILER=smtp.
    'transport' => env('WINNER_MAIL_TRANSPORT', env('APP_ENV') === 'local' && env('MAIL_MAILER') === 'smtp' ? 'smtp' : 'disabled'),
    'queue' => env('WINNER_MAIL_QUEUE', 'winner-notifications'),
    'graph' => [
        'mailbox' => env('WINNER_GRAPH_MAILBOX'),
        'tenant_id' => env('WINNER_GRAPH_TENANT_ID'),
        'client_id' => env('WINNER_GRAPH_CLIENT_ID'),
        'client_secret' => env('WINNER_GRAPH_CLIENT_SECRET'),
        'test_recipient' => env('WINNER_GRAPH_TEST_RECIPIENT'),
    ],
];
