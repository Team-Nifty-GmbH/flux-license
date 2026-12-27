<?php

namespace TeamNiftyGmbH\FluxLicense;

use FluxErp\Actions\User\CreateUser;
use FluxErp\Actions\User\UpdateUser;
use FluxErp\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\ComponentHookRegistry;
use Spatie\LaravelFlare\FlareConfig;
use Spatie\LaravelFlare\FlareServiceProvider;
use TeamNiftyGmbH\FluxLicense\Console\Commands\FluxLicenseCheckPackageUpdates;
use TeamNiftyGmbH\FluxLicense\Console\Commands\FluxLicenseSendUpdate;
use TeamNiftyGmbH\FluxLicense\Console\Commands\Install;
use TeamNiftyGmbH\FluxLicense\Console\Commands\MaintenanceBegin;
use TeamNiftyGmbH\FluxLicense\Console\Commands\MaintenanceEnd;
use TeamNiftyGmbH\FluxLicense\Http\Controllers\FiskalyTseDeviceController;
use TeamNiftyGmbH\FluxLicense\Http\Controllers\SystemStatusController;
use TeamNiftyGmbH\FluxLicense\Http\Middleware\AuthenticateLicenseKey;
use TeamNiftyGmbH\FluxLicense\Jobs\ReportUserActivation;
use TeamNiftyGmbH\FluxLicense\Listeners\ReportInstalledPackages;
use TeamNiftyGmbH\FluxLicense\Livewire\ConfirmBillableUserActivation;

class FluxLicenseServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('throttle:10,1')
            ->get('api/flux-license/system-status', SystemStatusController::class);

        // The license server calls this once per tenant and run, so the limit is wider than the status check's.
        Route::middleware(['throttle:60,1', AuthenticateLicenseKey::class])
            ->prefix('api/flux-license/fiskaly/tenants/{tenant}')
            ->where(['tenant' => '\\d{1,18}'])
            ->group(function (): void {
                Route::get('/', [FiskalyTseDeviceController::class, 'show']);
                Route::post('/', [FiskalyTseDeviceController::class, 'store']);
            });

        $this->loadJsonTranslationsFrom(__DIR__ . '/../lang');

        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], ReportInstalledPackages::class);

        // An unreachable license server must not undo saving the user, the daily run reports it again
        Event::listen(
            [
                'action.executed: ' . resolve_static(CreateUser::class, 'class'),
                'action.executed: ' . resolve_static(UpdateUser::class, 'class'),
            ],
            function (): void {
                rescue(fn (): int => Artisan::call('flux-license:send-update'));
            }
        );

        // Model events instead of the actions, so no way of activating a user goes unreported
        Event::listen(
            'eloquent.created: ' . resolve_static(User::class, 'class'),
            function (User $user): void {
                if ($user->is_active) {
                    ReportUserActivation::forUser($user);
                }
            }
        );

        Event::listen(
            'eloquent.updated: ' . resolve_static(User::class, 'class'),
            function (User $user): void {
                if ($user->is_active && $user->wasChanged('is_active')) {
                    ReportUserActivation::forUser($user);
                }
            }
        );
    }

    public function register(): void
    {
        $this->commands([
            FluxLicenseCheckPackageUpdates::class,
            FluxLicenseSendUpdate::class,
            Install::class,
            MaintenanceBegin::class,
            MaintenanceEnd::class,
        ]);

        $this->censorFiskalyKeysInFlare();

        // Livewire boots its hooks before this provider's boot() runs
        ComponentHookRegistry::register(ConfirmBillableUserActivation::class);

        $this->app->booted(function (): void {
            $scheduler = $this->app->make(Schedule::class);
            $scheduler->command(FluxLicenseSendUpdate::class)->daily();
            $scheduler->command(FluxLicenseCheckPackageUpdates::class)->dailyAt('03:00');
        });
    }

    /**
     * The fiskaly endpoint receives a unit key in its body; an error report must not carry it to Flare.
     */
    protected function censorFiskalyKeysInFlare(): void
    {
        if (! class_exists(FlareServiceProvider::class)) {
            return;
        }

        $censor = fn (FlareConfig $config) => $config->censorBodyFields('api_key', 'api_secret');

        // Flare may have registered before or after this provider; the Redactor reads the config lazily.
        if ($this->app->has(FlareConfig::class)) {
            $censor($this->app->make(FlareConfig::class));
        } else {
            FlareServiceProvider::configure($censor);
        }
    }
}
