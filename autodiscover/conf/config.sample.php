<?php

// Copied to /etc/ispconfig-autodiscover/config.php on install (root:ispapps, 0640).

return [
    // Host clients reach over HTTPS (Outlook SRV target, Autodiscover v2 URL).
    // Must match the certificate configured in the nginx vhost.
    'public_host' => 'autodiscover.example.com',

    // ISPConfig remote JSON API. The remote user only needs the function
    // group "Autodiscover functions" (autodiscover_lookup).
    'api_url' => 'https://panel.example.com:8080/remote/json.php',
    'api_user' => 'autodiscover',
    'api_password' => 'change-me',
    'api_verify_tls' => true,
    // Reach the panel locally while still validating its certificate name:
    // 'api_resolve' => 'panel.example.com:8080:127.0.0.1',

    'ports' => [
        'imaps' => 993,
        'submissions' => 465,
        'submission' => 587,
    ],

    'display_name' => 'E-Mail {domain}',
    'cache_ttl' => 300,
];
