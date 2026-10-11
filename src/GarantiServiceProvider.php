<?php

namespace CashierGaranti;

use CashierCore\Cashier;
use CashierGaranti\Garanti\Signature;
use CashierGaranti\Garanti\SwitchClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class GarantiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-garanti.php', 'cashier-garanti');

        $this->app->bind(Signature::class, fn ($app) => new Signature(
            (string) $app['config']['cashier-garanti.switch_id'],
            (string) $app['config']['cashier-garanti.switch_password'],
        ));

        $this->app->bind(SwitchClient::class, function ($app) {
            $config = $app['config']['cashier-garanti'];

            return new SwitchClient(
                $app->make(HttpFactory::class),
                $app->make(Signature::class),
                (string) $config['base_url'],
                (string) $config['user_id'],
                [
                    'timeout' => $config['http']['timeout'] ?? 45,
                    'connect_timeout' => $config['http']['connect_timeout'] ?? 10,
                    'logger' => $config['logger'] ?? null,
                ],
            );
        });

        $this->app->bind(GarantiGateway::class, fn ($app) => new GarantiGateway(
            $app->make(SwitchClient::class),
            $app->make(Signature::class),
            $app['config']['cashier-garanti'],
        ));
    }

    public function boot(): void
    {
        Cashier::extend('garanti', fn ($app) => $app->make(GarantiGateway::class));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-garanti.php' => $this->app->configPath('cashier-garanti.php'),
            ], 'cashier-garanti-config');
        }
    }
}
