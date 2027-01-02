<?php

declare(strict_types=1);

/*
 * Topside's glyph check on a painting thread, as a child process of the test that runs it: runs are set
 * here, and their shapes are asked for and drawn there.
 */

use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\ResourceRegistry;
use Surface\Drawing\CommandBuffer;
use Surface\Painting\Testing\BoxGlyphs;
use Surface\Painting\Testing\GlyphCheck;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Testing\WatchedScript;
use Surface\Painting\Routing\PaintingRouter;
use Surface\Contracts\Painting\PaintingRoute;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Jovian\Graphics\Metal\Painting\MetalPaintingBridge;

$autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
require $autoload;
require __DIR__.'/scene-check.php';

$app = makeMetalTextApp();
$registry = new ResourceRegistry();
$loop = new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000), new GuzzlePromiseEngine());
$router = new PaintingRouter($app, $loop, $autoload);

try {
    $painter = $router->painter('text', new MetalPaintingBridge($app), PaintingRoute::THREAD);
    $painter->takeShaders((new BoxGlyphs())->glyphShaders());
    $painter->takeShaders(RoleShaders::set('glsl'));
    $painter->prepare(GlyphCheck::geometry());
    $failures = GlyphCheck::failures(
        fn (CommandBuffer $buffer) => $loop->await($painter->submit($buffer))->ok ? $painter->memory() : null,
    );
    $painter->release();
} finally {
    $router->shutdown();
}

WatchedScript::report(['failures' => $failures]);
