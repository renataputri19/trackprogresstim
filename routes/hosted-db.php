<?php

use App\Http\Controllers\HostedDbController;
use App\Models\HostedApp;
use Illuminate\Support\Facades\Route;

/*
| App databases for hosted HTML apps: /{category}/{year}/{slug}/_db/...
| Loaded before web.php (see RouteServiceProvider) so web.php's catch-all
| hosted-app routes don't swallow these URLs. Middleware group "hosted-db":
| RENTAK session (for the app's visibility) but no CSRF token, since calls
| are authorised by the app's own bearer token, like Supabase.
*/

Route::prefix('{category}/{year}/{slug}/_db')
    ->where(['category' => HostedApp::SEGMENT_PATTERN, 'year' => '[0-9]{4}', 'slug' => HostedApp::SEGMENT_PATTERN])
    ->name('hosted-db.')
    ->group(function () {
        Route::match(['GET', 'POST'], 'rest/v1/rpc/{function}', [HostedDbController::class, 'rpc'])
            ->where('function', '[A-Za-z_][A-Za-z0-9_]*')->name('rpc');
        Route::match(['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'], 'rest/v1/{table}', [HostedDbController::class, 'rest'])
            ->where('table', '[A-Za-z_][A-Za-z0-9_]*')->name('rest');
        Route::post('auth/v1/token', [HostedDbController::class, 'token'])->name('token');
        Route::match(['GET', 'PUT'], 'auth/v1/user', [HostedDbController::class, 'user'])->name('user');
        Route::post('auth/v1/logout', [HostedDbController::class, 'logout'])->name('logout');
        // "Cek firewall" (Database page): the app's usual kinds of calls, sent
        // here to see whether a firewall in front of RENTAK lets them through.
        Route::any('cek-firewall/{rest?}', [HostedDbController::class, 'firewallCheck'])->where('rest', '.*')->name('firewall-check');
        Route::any('{rest?}', [HostedDbController::class, 'unsupported'])->where('rest', '.*')->name('unsupported');
    });
