<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin;

use App\Http\Middleware\HandleInertiaRequests;
use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterViews;
use Illuminate\Routing\Events\Routing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

final class Plugin extends AbstractPlugin
{
    public const PAGE = 'vito-disk-health.page';

    protected string $name = 'Disk Health & Mounts';

    protected string $description = 'Check expected mounts, scan local disk usage and preview cleanup candidates without deleting anything.';

    public function boot(): void
    {
        RegisterViews::make('vito-disk-health')->path(__DIR__.'/views')->register();
        RegisterServerFeature::make('disk-health')
            ->label($this->name)
            ->description($this->description)
            ->register();
        RegisterServerFeatureAction::make('disk-health', 'view')
            ->label('Open Disk Health')
            ->handler(OpenAction::class)
            ->register();

        Event::listen(Routing::class, static function (): void {
            if (Route::has(self::PAGE)) {
                return;
            }
            Route::middleware(['web', 'auth', 'has-project', 'can:manage,server'])
                ->withoutMiddleware(HandleInertiaRequests::class)
                ->prefix('servers/{server}/disk-health')
                ->name('vito-disk-health.')
                ->group(static function (): void {
                    Route::get('/', ['as' => 'page', 'uses' => Dashboard::class.'@show']);
                    Route::post('/inspect', ['as' => 'inspect', 'uses' => Dashboard::class.'@inspect'])->middleware('throttle:8,1');
                    Route::post('/expected', ['as' => 'save', 'uses' => Dashboard::class.'@save'])->middleware('throttle:8,1');
                });
        });
    }
}
