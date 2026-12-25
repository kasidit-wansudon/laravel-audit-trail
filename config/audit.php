<?php

return [

    // Columns that are never written to the log, in any model. A model adds its own with $auditExclude.
    // Columns with an "encrypted" or "hashed" cast are left out without being listed.
    'exclude' => ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'],

    // Entries younger than this cannot be purged, neither by the command nor over HTTP.
    'keep_days' => 90,

    'routes' => [
        'enabled' => true,
        'prefix' => 'api/audit-logs',
        // Must authenticate the user. With Sanctum: ['api', 'auth:sanctum'].
        'middleware' => ['api', 'auth'],
    ],

    // Attribute of the user that the API shows as "name".
    'user_name' => 'name',

];
