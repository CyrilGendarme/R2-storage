<?php

return [
    // This file belongs outside the web document root as .r2s-config.php.
    // Either credential type can be disabled by removing it; keep credentials server-side.
    'api_token' => 'REPLACE_WITH_A_RANDOM_SECRET',
    'api_keys' => [
        'replace-with-access-key-id' => 'REPLACE_WITH_64_HEX_SECRET',
    ],

    // Keep this directory outside the web document root.
    'storage_dir' => '/home/CPANEL_USER/private-r2-storage',

    // A conservative ceiling; increase only after testing your account's request limits.
    'max_object_bytes' => 1073741824,
];
