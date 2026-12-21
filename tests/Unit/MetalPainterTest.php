<?php

use Surface\Painting\Testing\SceneLog;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Testing\MemoryImage;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Painting\Testing\WatchedScript;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Painting\Shading\Shader;
use Surface\Contracts\Painting\Shading\ShaderSet;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\ShaderStage;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\VertexAttribute;
use Surface\Painting\Shading\ShaderCompiling;
use Jovian\Graphics\Metal\Painting\MetalPaintingBridge;

require_once dirname(__DIR__).'/Fixtures/scene-check.php';

afterEach(fn () => ShaderCompiling::close());

it('paints every shared scene offscreen with the reference role shaders', function () {
    $check = metalSceneCheck();
    $bridge = new MetalPaintingBridge(makeMetalApp($check->log()));
    expect($bridge->bringOnline())->toBeTrue();

    try {
        expect($check->painters($bridge))->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('draws a line Blend2D set as Blend2D itself draws it', function () {
    $check = metalSceneCheck();
    $app = makeMetalTextApp($check->log());
    $bridge = new MetalPaintingBridge($app);
    $blend2d = $app['painting-bridge:blend2d'];
    expect($bridge->bringOnline())->toBeTrue()
        ->and($blend2d->bringOnline())->toBeTrue();

    try {
        expect($check->text($bridge, $blend2d, bodyLine()))->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue()
            ->and($blend2d->takeOffline())->toBeTrue();
    }
});

it('paints every shared scene and a line of text on a painting thread, compiling the shaders there', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-scenes.php', ['thread'], 120.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe(['failures' => []], $run['output']);
})->skip(!extension_loaded('parallel'), 'A painting thread needs ext-parallel, which a thread-safe PHP loads.');

it('draws a caller\'s own shader by instance, with three textures and a capture of the frame so far', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    expect($bridge->bringOnline())->toBeTrue();

    $shaders = dirname(__DIR__).'/Fixtures/shaders';
    $tiles = new ShaderSet('door', new Shader('tiles', null, [
        new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents("{$shaders}/tiles.vert")),
        new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents("{$shaders}/tiles.frag")),
    ]));
    $target = posi_mem_alloc(64 * 64 * 4);
    $red = posi_mem_alloc(4);
    $green = posi_mem_alloc(4);
    posi_mem_write($red, pack('V', 0xFFFF0000));
    posi_mem_write($green, pack('V', 0xFF00FF00));
    $painter = $bridge->painter('door');

    try {
        expect($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->load($tiles))->toBeTrue()
            ->and($painter->prepare(new SurfaceGeometry(64, 64), PixelFormat::ARGB8888, new PixelMemory($target, 256)))->toBeTrue();

        // Three squares across the middle row, each 12 pixels wide: at x 16, 32 and 48.
        $layout = new VertexLayout(
            16,
            VertexStep::INSTANCE,
            new VertexAttribute(0, VertexFormat::FLOAT_2, 0),
            new VertexAttribute(1, VertexFormat::UBYTE_4_NORMALIZED, 8),
            new VertexAttribute(2, VertexFormat::UINT, 12),
        );
        $mesh = $painter->mesh(
            pack('g2C4V', -0.5, 0.0, 255, 255, 255, 255, 0)
            .pack('g2C4V', 0.0, 0.0, 255, 255, 255, 255, 1)
            .pack('g2C4V', 0.5, 0.0, 128, 128, 128, 255, 2),
            $layout,
        );

        expect($mesh)->not->toBeNull();

        $painter->begin();
        $painter->paint(0xFF0000FF);
        $behind = $painter->capture();
        $drawn = $painter->draw('tiles', $mesh, 4, 3, pack('g4', 0.1875, 0.1875, 0.0, 0.0), [
            1 => new MemoryImage(1, 1, PixelFormat::ARGB8888, new PixelMemory($red, 4)),
            2 => new MemoryImage(1, 1, PixelFormat::ARGB8888, new PixelMemory($green, 4)),
            3 => $behind,
        ]);
        $painter->end();

        $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($target, 4, ($y * 64 + $x) * 4))[1];

        expect($drawn)->toBeTrue()
            ->and($log->warnings())->toBe([])
            ->and($pixel(16, 32))->toBe(0xFFFF0000)
            ->and($pixel(32, 32))->toBe(0xFF00FF00)
            ->and($pixel(48, 32))->toBe(0xFF000080)
            ->and($pixel(24, 32))->toBe(0xFF0000FF)
            ->and($pixel(32, 8))->toBe(0xFF0000FF);
    } finally {
        $painter->release();
        posi_mem_free($target);
        posi_mem_free($red);
        posi_mem_free($green);
        expect($bridge->takeOffline())->toBeTrue();
    }
});
