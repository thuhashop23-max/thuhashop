<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Storage Asset Streaming Fallback Route
|--------------------------------------------------------------------------
| Ensures that any uploaded media or file in storage/app/public can always be
| downloaded and displayed, even if symlink or static alias is missing on shared hosting.
*/
Route::get('/storage/{path}', function (string $path) {
    // Block traversal, null bytes, and executable/active-HTML file types
    if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
        abort(403);
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (in_array($ext, ['php', 'phtml', 'phar', 'html', 'htm', 'js', 'sh', 'bat', 'exe'], true)) {
        abort(403);
    }

    $safeResolve = static function (string $baseDir, string $relPath): ?string {
        $baseReal = realpath($baseDir);
        if (! $baseReal) {
            return null;
        }
        $targetReal = realpath($baseReal . DIRECTORY_SEPARATOR . ltrim($relPath, '/\\'));
        if (! $targetReal || ! is_file($targetReal)) {
            return null;
        }
        if (! str_starts_with($targetReal, $baseReal . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $targetReal;
    };

    $resolved = $safeResolve(storage_path('app/public'), $path)
        ?? $safeResolve(public_path('storage'), $path);

    if ($resolved) {
        return response()->file($resolved, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=2592000',
        ]);
    }

    abort(404);
})->where('path', '.*');

/*
|--------------------------------------------------------------------------
| Web Routes - Single Page Application (React)
|--------------------------------------------------------------------------
| All web navigation is routed to the React single-page application view.
| API requests are handled by routes/api.php under /api.
*/
Route::get('/{any}', function () {
    return view('app');
})->where('any', '^(?!(api|storage)).*$');
