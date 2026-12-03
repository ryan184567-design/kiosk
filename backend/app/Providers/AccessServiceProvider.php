<?php

namespace App\Providers;

use App\Api\Access\Services\AccessSampleService;
use App\Api\Access\Services\AccessService;
use Illuminate\Support\ServiceProvider;

class AccessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccessService::class, function ($app) {
            $useSample = config('access.use_sample_data');
            return $useSample ? new AccessSampleService() : new AccessService();
        });
    }
}
