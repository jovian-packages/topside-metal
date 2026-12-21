<?php

/*
 * The app and the scene check this package's tests share, the routed-scenes child included. The
 * app is one that paints with Metal and compiles topside's reference role shaders from GLSL 450:
 * glslang makes SPIR-V, and SPIRV-Cross writes it as MSL.
 */

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Painting\Testing\SceneCheck;
use Surface\Painting\Testing\SamplePoint;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\PaintingServiceProvider;
use Jovian\Graphics\Metal\Providers\MetalServiceProvider;
use Jovian\Graphics\Metal\Tests\Fixtures\SceneProvider;
use Jovian\Graphics\Metal\Tests\Fixtures\TextLine;
use Surface\Contracts\Drawing\Commands\FontSource;

function makeMetalApp(?object $log = null): RenderedInstance
{
    $root = dirname(__DIR__, 2);
    $app = new RenderedInstance($root);
    $app->registerInstance('config', new Repository([
        'painting' => require "{$root}/vendor/venusian/topside/config/painting.php",
    ]));
    $app['config']['painting.compilers'] = ['reference'];
    $app['config']['painting.shader-compilers.reference.provider'] = SceneProvider::class;
    $app['config']['painting.shader-cache'] = null;

    if (!is_null($log)) {
        $app->registerInstance('log', $log);
    }

    foreach ([PaintingServiceProvider::class, SceneProvider::class, MetalServiceProvider::class] as $provider) {
        $app->register($provider);
    }

    return $app;
}

function makeMetalTextApp(?object $log = null): RenderedInstance
{
    $app = makeMetalApp($log);
    $app['config']['painting.default'] = 'metal';
    $app['config']['painting.text'] = 'blend2d';

    return $app;
}

function bodyLine(): TextLine
{
    return new TextLine(new FontSource('/System/Library/Fonts/Helvetica.ttc'), 32.0, 'Hamburgefonstiv 0123');
}

/**
 * Every shared scene, drawn with the reference role shaders.
 */
function metalSceneCheck(): SceneCheck
{
    return (new SceneCheck(
        fn(int $bytes) => posi_mem_alloc($bytes),
        fn(int $address, string $bytes) => posi_mem_write($address, $bytes),
        fn(int $address, int $bytes, int $offset) => posi_mem_read($address, $bytes, $offset),
        fn(int $address) => posi_mem_free($address),
    ))
        ->shaders(RoleShaders::set('glsl'))
        // A shader painter blends with factors: NORMAL, SCREEN and ADD; every other mode draws as NORMAL.
        ->fallback('blend_modes', 'does not support blend mode', fn(SamplePoint $point) => !in_array(
            $point->blend_mode,
            [BlendMode::NORMAL, BlendMode::SCREEN, BlendMode::ADD],
            true,
        ))
        ->fallback('blend_inside_clip', 'does not support blend mode [MULTIPLY]');
}
