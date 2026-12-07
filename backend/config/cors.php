<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => [
        'https://crm.popstarmember.com',
        'http://popstar.localhost',
        'https://popstar.localhost',
        'http://member.popstar.localhost',
        'https://member.popstar.localhost',
    ],

    // Match local loopback origins with optional ports without allowing spoofs like localhost.evil.com.
    'allowed_origins_patterns' => [
        '#^http://127\.0\.0\.1(?::[0-9]+)?\z#',
        '#^http://localhost(?::[0-9]+)?\z#',
    ],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Cache-Control',
        'Content-Type',
        'Origin',
        'X-CSRF-TOKEN',
        'X-Requested-With',
        'X-Sync-Token',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => ['Retry-After'],

    'max_age' => 3600,

    'supports_credentials' => true,

];
