<?php

namespace CashierGaranti;

use CashierCore\Cashier;
use Illuminate\Support\ServiceProvider;

class GarantiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-garanti.php', 'cashier-garanti');

        // The default connection; others resolve through Cashier::gateway('garanti:name') / Garanti::gateway('name').
        $this->app->bind(GarantiGateway::class, fn ($app) => GarantiGateway::make(GarantiConfig::fromConfig($app['config']['cashier-garanti'])));
    }

    public function boot(): void
    {
        Cashier::extend('garanti', fn ($app, ?string $connection = null) => $connection === null
            ? $app->make(GarantiGateway::class)
            : GarantiGateway::make(GarantiConfig::fromConfig($app['config']['cashier-garanti'], $connection)));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-garanti.php' => $this->app->configPath('cashier-garanti.php'),
            ], 'cashier-garanti-config');
        }
    }
}
