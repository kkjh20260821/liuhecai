<?php

use Monolog\Handler\StreamHandler;
use Monolog\Level;

return [
    'default' => [
        'handlers' => [[
            'class' => StreamHandler::class,
            'constructor' => [runtime_path('logs/app.log'), Level::Debug],
        ]],
    ],
];
