<?php

declare(strict_types=1);

namespace App\Modules\Domains;

use App\Modules\Domains\Registrar\NullRegistrar;
use App\Modules\Domains\Registrar\Registrar;
use App\Modules\Domains\Registrar\RegistrarGateway;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class DomainsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Registrar::class, function () {
            return match ($driver = (string) config('nelsis.registrar.driver', 'accounts')) {
                // kill switch: every availability question answers "unknown"
                'null' => new NullRegistrar,
                // normal mode: each TLD goes to the registrar account assigned to it (and unknown when none is)
                'accounts' => new RegistrarGateway,
                default => throw new InvalidArgumentException("Registrar driver [{$driver}] is not implemented."),
            };
        });
    }
}
