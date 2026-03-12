<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Webhook endpoint.
 *
 * This route is intentionally excluded from CSRF verification.
 * In a full Laravel application, add this URI to the $except array
 * in app/Http/Middleware/VerifyCsrfToken.php, or use the withoutMiddleware()
 * method if the application is API-only (no web CSRF middleware applied).
 *
 * Signature verification is handled inside the controller,
 * so no additional API authentication middleware is applied here.
 */
Route::post('/webhooks', [WebhookController::class, 'handle']);
