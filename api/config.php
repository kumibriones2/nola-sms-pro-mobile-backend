<?php

return [
    'SEMAPHORE_API_KEY' => getenv('SEMAPHORE_API_KEY') ?: '',
    'SEMAPHORE_URL' => getenv('SEMAPHORE_URL') ?: 'https://api.semaphore.co/api/v4/messages',

    'SENDER_IDS' => [
        'NOLACRM',
        'BRANCH1',
        'BRANCH2'
    ],

    'FIREBASE_DB_URL' => getenv('FIREBASE_DB_URL') ?: '',
];