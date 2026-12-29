<?php

declare(strict_types=1);

/*
 * On a painting thread: a package's drawer, named in config.painting.drawers, is told to upload a
 * mesh and then draws it between two filled rectangles of a recording, as a child process of the
 * test that runs it. It reports the pixels read back; nothing is timed.
 */

use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\ResourceRegistry;
use Surface\Drawing\CommandBuffer;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Testing\WatchedScript;
use Surface\Painting\Routing\PaintingRouter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Painting\PaintingRoute;
use Surface\Contracts\Painting\Shading\Shader;
use Surface\Contracts\Painting\Shading\ShaderSet;
use Surface\Contracts\Painting\Shading\ShaderStage;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Jovian\Graphics\Metal\Painting\MetalPaintingBridge;
use Jovian\Graphics\Metal\Tests\Fixtures\MeshDrawerProvider;

$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
require $autoload;
require __DIR__.'/scene-check.php';

$app = makeMetalApp();
$app['config']['painting.drawers'] = ['mesh' => MeshDrawerProvider::class];

$registry = new ResourceRegistry();
$loop = new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000), new GuzzlePromiseEngine());
$router = new PaintingRouter($app, $loop, $autoload);
$address = posi_mem_alloc(64 * 64 * 4);
$solids = new ShaderSet('solids', new Shader('solid-mesh', null, [
    new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents(__DIR__.'/shaders/solid-mesh.vert')),
    new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents(__DIR__.'/shaders/solid-mesh.frag')),
]));

try {
    $painter = $router->painter('main', new MetalPaintingBridge($app), PaintingRoute::THREAD);

    $roles = $painter->takingShaders(RoleShaders::set('glsl'));
    $own = $painter->takingShaders($solids);
    $preparing = $painter->preparing(new SurfaceGeometry(64, 64), PixelFormat::ARGB8888, new PixelMemory($address, 256));
    $uploading = $painter->tell('mesh', 'upload');
    $uploading_settled_at_return = $uploading->settled();

    // A red rectangle over the whole picture, the drawer's blue square, a green rectangle in its middle.
    $buffer = new CommandBuffer();
    $buffer->fillRect(0.0, 0.0, 64.0, 64.0, 0xFF << 24 | 0xFF0000);
    $buffer->drawWith('mesh');
    $buffer->fillRect(24.0, 24.0, 16.0, 16.0, 0xFF << 24 | 0x00FF00);
    $buffer->finish();
    $frame = $painter->submit($buffer);

    $taken = [$loop->await($roles), $loop->await($own)];
    $prepared = $loop->await($preparing);
    $uploaded = $loop->await($uploading);
    $answer = $loop->await($frame);

    $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($address, 4, ($y * 64 + $x) * 4))[1];
    $under = $pixel(4, 4);
    $mesh = $pixel(20, 20);
    $over = $pixel(32, 32);

    // A drawer nobody registered draws nothing and the frame is still painted.
    $buffer = new CommandBuffer();
    $buffer->fillRect(0.0, 0.0, 64.0, 64.0, 0xFF << 24 | 0xFF0000);
    $buffer->drawWith('nobody');
    $buffer->finish();
    $without = $loop->await($painter->submit($buffer));
    $unknown = $pixel(20, 20);

    $released = $loop->await($painter->releasing());
} finally {
    $router->shutdown();
    posi_mem_free($address);
}

WatchedScript::report([
    'uploading_settled_at_return' => $uploading_settled_at_return,
    'taken' => $taken,
    'prepared' => $prepared,
    'uploaded' => $uploaded,
    'frame' => ['ok' => $answer->ok, 'error' => $answer->error],
    'under' => $under,
    'mesh' => $mesh,
    'over' => $over,
    'without' => ['ok' => $without->ok, 'error' => $without->error],
    'unknown' => $unknown,
    'released' => $released,
]);
