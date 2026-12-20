<?php

chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';
// This project has one HTTP process; server.listen enables the standard app on Windows.
support\App::run();
