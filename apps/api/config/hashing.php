<?php

return [
    /*
    | Argon2id (RFC 9106) for every password. Existing bcrypt hashes still verify and are upgraded on the
    | next successful sign-in (Hash::needsRehash). `verify` is off so that upgrade path works; password_verify
    | itself is algorithm-safe.
    */
    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => (int) env('BCRYPT_ROUNDS', 12),
        'verify' => false,
        'limit' => null,
    ],

    'argon' => [
        'memory' => (int) env('ARGON_MEMORY', 65536), // KiB
        'threads' => (int) env('ARGON_THREADS', 1),
        'time' => (int) env('ARGON_TIME', 4),
        'verify' => false,
    ],

    'rehash_on_login' => true,
];
