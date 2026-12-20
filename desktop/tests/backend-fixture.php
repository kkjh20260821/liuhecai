<?php
// Launch the delivered API with every mutable path isolated by the smoke runner.
function runtime_path(string $path = ''): string {
    $base = getenv('DFH_DESKTOP_TEST_RUNTIME');
    if (!$base) throw new RuntimeException('Missing test runtime');
    return $base . ($path === '' ? '' : DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR));
}
chdir(dirname(__DIR__, 2) . '/backend');
require getcwd() . '/vendor/autoload.php';
$argv = $_SERVER['argv'] = [__FILE__, 'start'];
support\App::run();
