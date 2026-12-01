<?php

return [
    'enabled' => (bool) env('GOOGLE_CS_ENABLED', false),
    'client_id' => env('GOOGLE_CS_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CS_CLIENT_SECRET'),
    'redirect_uri' => env('GOOGLE_CS_REDIRECT_URI'),
    'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
    'token_endpoint' => 'https://oauth2.googleapis.com/token',
    'revocation_endpoint' => 'https://oauth2.googleapis.com/revoke',
    'userinfo_endpoint' => 'https://openidconnect.googleapis.com/v1/userinfo',
    'environment_endpoint' => 'https://cloudshell.googleapis.com/v1/users/me/environments/default',
    'scopes' => ['openid', 'email', 'https://www.googleapis.com/auth/cloud-platform'],
    'http_timeout_seconds' => 8,
    'connect_timeout_seconds' => 3,
    'max_test_recipients' => 1,
    // Cloud Shell final-hop SMTP is a separate, permanently locked capability until its gate passes.
    'live_transport_enabled' => false,
];
