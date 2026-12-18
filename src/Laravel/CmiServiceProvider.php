<?php

declare(strict_types=1);

namespace CMI\Laravel;

use CMI\Api\CMIApiClient;
use CMI\Laravel\Console\CheckCommand;
use CMI\Laravel\Console\OrderHistoryCommand;
use CMI\Laravel\Console\OrderStatusCommand;
use CMI\Laravel\Http\Controllers\CallbackController;
use CMI\Laravel\Http\Controllers\ReturnController;
use CMI\Standard\CMIPaymentGateway;
use CMI\Support\Log;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

final class CmiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/cmi.php', 'cmi');

        $this->app->singleton(CmiManager::class, static fn (Container $app): CmiManager => new CmiManager($app));
        $this->app->alias(CmiManager::class, 'cmi');
        $this->app->bind(CMIPaymentGateway::class, static fn (Container $app): CMIPaymentGateway => $app->make(CmiManager::class)->gateway());
        $this->app->bind(CMIApiClient::class, static fn (Container $app): CMIApiClient => $app->make(CmiManager::class)->api());
    }

    public function boot(): void
    {
        // The package's warnings go to your log channel (resolved on the first message only).
        Log::setLoggerResolver(function (): LoggerInterface {
            $channel = $this->app->make('config')->get('cmi.log_channel');
            $log = $this->app->make('log');

            return is_string($channel) && $channel !== '' ? $log->channel($channel) : $log->driver();
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/cmi.php' => $this->app->configPath('cmi.php')], 'cmi-config');
            $this->commands([CheckCommand::class, OrderStatusCommand::class, OrderHistoryCommand::class]);
        }

        $this->registerRoutes();
    }

    private function registerRoutes(): void
    {
        $config = $this->app->make('config');
        if (!$config->get('cmi.routes.enabled', true)) {
            return;
        }
        $prefix = $config->get('cmi.routes.prefix', 'cmi');
        $prefix = trim(is_string($prefix) ? $prefix : 'cmi', '/');
        $this->keepCallbackValuesUntouched($prefix);

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        /** @var Router $router */
        $router = $this->app->make('router');
        $callbackMethods = $config->get('cmi.support_get_method', false) ? ['GET', 'POST'] : ['POST'];
        $router->group([
            'prefix' => $prefix,
            'domain' => $config->get('cmi.routes.domain'),
            // Never the "web" group: CMI cannot send a CSRF token, and the HASH is the protection.
            'middleware' => (array) $config->get('cmi.routes.middleware', []),
            'as' => 'cmi.',
        ], static function (Router $router) use ($callbackMethods): void {
            $router->match($callbackMethods, 'callback', CallbackController::class)->name('callback');
            $router->match(['GET', 'POST'], 'ok', [ReturnController::class, 'ok'])->name('return.ok');
            $router->match(['GET', 'POST'], 'fail', [ReturnController::class, 'fail'])->name('return.fail');
        });
    }

    /**
     * The routes read CMI's raw body, so TrimStrings and ConvertEmptyStringsToNull cannot change
     * what is hashed. They are also told to skip these paths, for requests without a raw body.
     */
    private function keepCallbackValuesUntouched(string $prefix): void
    {
        $skip = static fn (Request $request): bool => $request->is(...($prefix === '' ? ['callback', 'ok', 'fail'] : [$prefix . '/*']));
        foreach ([
            'Illuminate\\Foundation\\Http\\Middleware\\TrimStrings',
            'Illuminate\\Foundation\\Http\\Middleware\\ConvertEmptyStringsToNull',
        ] as $middleware) {
            if (class_exists($middleware) && method_exists($middleware, 'skipWhen')) {
                $middleware::skipWhen($skip);
            }
        }
    }
}
