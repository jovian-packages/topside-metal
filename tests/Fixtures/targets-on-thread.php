<?php

declare(strict_types=1);

/*
 * On a painting thread: a package's drawer makes a target of its own shape, draws into it, and shows
 * it over a frame twice its size, as a child process of the test that runs it. It reports the pixels
 * read back; nothing is timed.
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
use Jovian\Graphics\Metal\Tests\Fixtures\TargetDrawerProvider;

$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
require $autoload;
require __DIR__.'/scene-check.php';

$app = makeMetalApp();
$app['config']['painting.drawers'] = ['targets' => TargetDrawerProvider::class];

$registry = new ResourceRegistry();
$loop = new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000), new GuzzlePromiseEngine());
$router = new PaintingRouter($app, $loop, $autoload);
$address = posi_mem_alloc(64 * 40 * 4);
$tints = new ShaderSet('tints', new Shader('tint', null, [
    new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents(__DIR__.'/shaders/tint.vert')),
    new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents(__DIR__.'/shaders/tint.frag')),
]));

try {
    $painter = $router->painter('main', new MetalPaintingBridge($app), PaintingRoute::THREAD);

    $taking = [$painter->takingShaders(RoleShaders::set('glsl')), $painter->takingShaders($tints)];
    $preparing = $painter->preparing(new SurfaceGeometry(64, 40), PixelFormat::ARGB8888, new PixelMemory($address, 256));
    $making = $painter->tell('targets', 'make');

    $buffer = new CommandBuffer();
    $buffer->fillRect(0.0, 0.0, 64.0, 40.0, 0xFF << 24 | 0x00FF00);
    $buffer->drawWith('targets');
    $buffer->finish();
    $frame = $painter->submit($buffer);

    $taken = [$loop->await($taking[0]), $loop->await($taking[1])];
    $prepared = $loop->await($preparing);
    $made = $loop->await($making);
    $answer = $loop->await($frame);

    $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($address, 4, ($y * 64 + $x) * 4))[1];
    $pixels = [$pixel(0, 0), $pixel(29, 20), $pixel(30, 20), $pixel(63, 39)];
    $released = $loop->await($painter->releasing());
} finally {
    $router->shutdown();
    posi_mem_free($address);
}

WatchedScript::report([
    'taken' => $taken,
    'prepared' => $prepared,
    'made' => $made,
    'frame' => ['ok' => $answer->ok, 'error' => $answer->error],
    'pixels' => $pixels,
    'released' => $released,
]);
