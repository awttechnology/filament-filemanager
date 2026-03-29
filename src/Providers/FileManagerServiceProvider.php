<?php

namespace AwtTechnology\FilamentFileManager\Providers;

use AwtTechnology\FilamentFileManager\Http\Middleware\AccessPanelPermission;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class FileManagerServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('filament-filemanager')
            ->hasConfigFile()
            //->hasViews()
            ->hasInstallCommand(
                function (InstallCommand $command) {
                    $command
                        ->publishConfigFile()
                        ->copyAndRegisterServiceProviderInApp()
                        ->askToStarRepoOnGitHub($this->getAssetPackageName());
                }
            );
    }

    public function packageRegistered(): void
    {
    }

    public function packageBooted(): void
    {
        // Load package views
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'filament-filemanager');
        // Load package routes
        \AwtTechnology\FilamentFileManager\Controllers\FileManagerController::routes();

        app('router')->aliasMiddleware('filemanger.permission', AccessPanelPermission::class);
    }

    protected function getAssetPackageName(): ?string
    {
        return 'amirhellboy/filament-filemanager';
    }

}
