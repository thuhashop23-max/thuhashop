<?php

use App\Console\Commands\AutoSubmitExpiredExamsCommand;
use App\Console\Commands\RunScheduledBackupCommand;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
        RunScheduledBackupCommand::class,
        AutoSubmitExpiredExamsCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

$externalEnvDir = dirname(__DIR__, 3).'/.main-env';
if (is_file($externalEnvDir.'/.env')) {
    $app->useEnvironmentPath($externalEnvDir);
}

return $app;
