<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // PVit is the single payment aggregator (Singpay is dormant, E-Billing removed).
        $this->app->bind(\App\Services\Payments\PaymentGateway::class, \App\Services\Payments\PvitGateway::class);
        $this->app->bind(\App\Services\Payments\PaymentProviderInterface::class, \App\Services\Payments\PvitProvider::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        //
    }
}
