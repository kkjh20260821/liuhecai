<?php

use Webman\Route;

Route::any('/api/admin/security-config/{path:.*}', [app\controller\SecurityController::class, 'handle']);
Route::any('/api/admin/security-config', [app\controller\SecurityController::class, 'handle']);
Route::any('/api/{path:.*}', [app\controller\ApiController::class, 'handle']);
Route::any('/health', [app\controller\ApiController::class, 'health']);
Route::disableDefaultRoute();
