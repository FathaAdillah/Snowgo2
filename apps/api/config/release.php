<?php

return [
    'migration_scheme' => env('MIGRATION_SCHEME', 'migration'),
    'seed_profile' => env('SEED_PROFILE', 'master'),
    'super_admin_email' => env('BOOTSTRAP_SUPER_ADMIN_EMAIL', ''),
    'fresh_database_confirmation' => env('FRESH_DATABASE_CONFIRMATION', ''),
];
