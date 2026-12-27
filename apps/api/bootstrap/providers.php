<?php

use App\Core\Providers\CoreServiceProvider;
use App\Core\Providers\ModuleServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    CoreServiceProvider::class,
    ModuleServiceProvider::class,
    AppServiceProvider::class,
    HorizonServiceProvider::class,
];
