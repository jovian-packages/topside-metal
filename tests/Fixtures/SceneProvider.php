<?php

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use Surface\Painting\Shading\ShaderCompilerManager;
use Voyager\NutsAndBolts\ServiceProvider;

/** Registered in both the application and its painting thread. */
final class SceneProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(ShaderCompilerManager::class, static function (ShaderCompilerManager $manager) {
            $manager->extend('reference', static fn () => new ReferenceCompiler());
        });
        $this->app->registerSingleton('painting-bridge:blend2d', static fn ($app) => new TextBridge($app));
    }
}
