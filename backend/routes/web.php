<?php

use Illuminate\Support\Facades\Route;

// This application is an API. The UI is the separate Next.js frontend.
Route::get('/', fn () => response()->json([
    'success' => true,
    'message' => 'Auto Diag ERP API. See /api/v1.',
]));
