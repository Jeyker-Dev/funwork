<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default blocked paths
    |--------------------------------------------------------------------------
    |
    | Used by projects that have not set their own list. A command whose text
    | names one of these paths needs explicit approval in the Ask card. The
    | match is a plain substring check; it never refuses a command by itself.
    |
    */

    'default_blocked_paths' => [
        '.env',
        'database/migrations/',
        '.github/',
        'Dockerfile',
        'compose',
        'scripts/deploy',
    ],
];
