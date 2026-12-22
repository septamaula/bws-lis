<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    if ($request->expectsJson() || app()->runningUnitTests()) {
        return response()->json([
            'service' => 'BWS Learning Integrated System (LIS) — Backend REST API',
            'framework' => 'Laravel '.app()->version(),
            'php' => PHP_VERSION,
            'status' => 'running',
            'endpoints' => [
                'api_health' => url('/api/health'),
                'fe_ops_portal' => app()->isProduction() ? url('/admin') : 'http://localhost:5173',
                'pwa_learner_portal' => app()->isProduction() ? url('/admin/employee') : 'http://localhost:5173/employee',
            ],
        ]);
    }

    return view('portal_hub');
});

Route::get('/mobile/{any?}', function () {
    return redirect(app()->isProduction() ? url('/admin/employee') : 'http://localhost:5173/employee');
})->where('any', '.*');

Route::get('/login', function () {
    return response()->json(['message' => 'Unauthenticated.'], 401);
})->name('login');
