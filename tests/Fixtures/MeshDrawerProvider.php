<?php

declare(strict_types=1);

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use Voyager\NutsAndBolts\ServiceProvider;
use Surface\Painting\PaintingDrawerRepository;

/**
 * Registers the mesh drawer as "mesh", the way a package's provider registers its own drawer.
 */
final class MeshDrawerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(PaintingDrawerRepository::class)->register('mesh', fn () => new MeshDrawer());
    }
}
