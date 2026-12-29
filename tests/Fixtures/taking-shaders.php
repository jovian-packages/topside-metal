<?php

declare(strict_types=1);

/*
 * On a painting thread: the reference role shaders taken whole by promise, then a prepare and a
 * frame asked for by promise right after, as a child process of the test that runs it. It reports
 * what this side saw while each was still owed; nothing is timed.
 */

use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\ResourceRegistry;
use Surface\Drawing\PathBuilder;
use Surface\Drawing\CommandBuffer;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Testing\WatchedScript;
use Surface\Painting\Routing\PaintingRouter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Painting\PaintingRoute;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Jovian\Graphics\Metal\Painting\MetalPaintingBridge;

$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
require $autoload;
require __DIR__.'/scene-check.php';

$app = makeMetalApp();
$registry = new ResourceRegistry();
$loop = new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000), new GuzzlePromiseEngine());
$router = new PaintingRouter($app, $loop, $autoload);
$address = posi_mem_alloc(64 * 64 * 4);

try {
    $painter = $router->painter('main', new MetalPaintingBridge($app), PaintingRoute::THREAD);

    $taking = $painter->takingShaders(RoleShaders::set('glsl'));
    $taking_settled_at_return = $taking->settled();

    // Tasks of this script's own, run by the loop while the set is still being compiled on the thread.
    $tasks_run_while_owed = 0;

    while (!$taking->settled()) {
        $loop->await($loop->defer(function () use (&$tasks_run_while_owed): bool {
            $tasks_run_while_owed++;

            return true;
        }));
    }

    $taken = $loop->await($taking);

    $preparing = $painter->preparing(new SurfaceGeometry(64, 64), PixelFormat::ARGB8888, new PixelMemory($address, 256));
    $preparing_settled_at_return = $preparing->settled();

    $buffer = new CommandBuffer();
    $buffer->fillRect(0.0, 0.0, 64.0, 64.0, 0xFF << 24 | 0xFF0000);
    $buffer->fill((new PathBuilder())->rect(8.0, 8.0, 16.0, 16.0)->path(), 0xFF << 24 | 0x00FF00);
    $buffer->finish();
    $frame = $painter->submit($buffer);
    $frame_settled_at_return = $frame->settled();

    $prepared = $loop->await($preparing);
    $answer = $loop->await($frame);
    $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($address, 4, ($y * 64 + $x) * 4))[1];
    $rectangle = $pixel(40, 40);
    $path = $pixel(12, 12);
    $released = $loop->await($painter->releasing());
} finally {
    $router->shutdown();
    posi_mem_free($address);
}

WatchedScript::report([
    'taking_settled_at_return' => $taking_settled_at_return,
    'tasks_ran_while_owed' => $tasks_run_while_owed > 0,
    'taken' => $taken,
    'preparing_settled_at_return' => $preparing_settled_at_return,
    'frame_settled_at_return' => $frame_settled_at_return,
    'prepared' => $prepared,
    'frame' => ['ok' => $answer->ok, 'error' => $answer->error],
    'rectangle' => $rectangle,
    'path' => $path,
    'released' => $released,
]);
