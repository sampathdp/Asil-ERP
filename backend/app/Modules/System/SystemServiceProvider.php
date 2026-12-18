<?php

namespace App\Modules\System;

use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Support\ServiceProvider;

class SystemServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DocumentNumberGenerator::class);
    }
}
