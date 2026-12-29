<?php

use Surface\Drawing\CommandBuffer;
use Surface\Painting\Testing\SceneLog;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Shading\ShaderCompiling;
use Surface\Painting\Routing\PaintingRouter;
use Surface\Painting\Routing\RoutedSurfaceHost;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Painting\PaintingRoute;
use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\ResourceRegistry;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Jovian\Graphics\Metal\Tests\Fixtures\WindowPicture;

require_once dirname(__DIR__).'/Fixtures/scene-check.php';

/*
 * Run this file alone, with Angel's go-ahead: it opens one window.
 *
 * The painter is made through the router, on a painting thread where this PHP has one and inline
 * where it has not. What it draws on is made on this side, the window's. A whole frame is painted,
 * then a frame that changes one rectangle, and the window's own picture is read from the system
 * each time: nothing is read from the painter.
 */
it('shows a whole frame and then a changed rectangle on a window, through a route, as the system sees the window', function () {
    $log = new SceneLog();
    $app = makeMetalApp($log);
    $painting = $app['painting-bridge:metal'];
    expect($painting->bringOnline())->toBeTrue();

    $application = NSApplication::sharedApplication();
    $application->setActivationPolicy(NSApplicationActivationPolicy::REGULAR);
    $application->finishLaunching();
    // No title bar, so the window's picture is its content and nothing else.
    $window = NSWindow::initWithContentRectStyleMaskBackingDefer(
        new NSRect(120, 120, 320, 240), NSWindowStyleMask::BORDERLESS, NSBackingStoreType::BUFFERED, false,
    );
    $window->setReleasedWhenClosed(false);
    $host_side = new RoutedSurfaceHost($painting);
    $surface = $host_side->drawingSurface();
    $registry = new ResourceRegistry();
    $loop = new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000), new GuzzlePromiseEngine());
    $router = new PaintingRouter($app, $loop, dirname(__DIR__, 2).'/vendor/autoload.php');
    $route = extension_loaded('parallel') ? PaintingRoute::THREAD : PaintingRoute::INLINE;
    $painter = $router->painter('main', $painting, $route);

    try {
        $view = $window->contentView();
        $view->setWantsLayer(true);
        $window->orderFront(null);
        $application->updateWindows();
        $host = $view->layer();
        $pixels = $view->convertRectToBacking($view->bounds());
        $geometry = new SurfaceGeometry((int) round($pixels->width), (int) round($pixels->height), $window->backingScaleFactor());
        $layers = static fn () => array_map(static fn ($layer) => $layer->pointer(), $host->sublayers());
        $before = $layers();

        expect($window->isVisible())->toBeTrue()
            ->and($host_side->place($geometry, new NativeHandle(NativeHandleKind::COCOA_LAYER, $host->pointer())))->toBeTrue()
            ->and($loop->await($painter->takingShaders(RoleShaders::set('glsl'))))->toBeTrue();

        $preparing = $painter->preparingOn($surface);

        // The Metal layer was made and joined here, on the window's side, before the prepare was answered.
        expect($layers())->toHaveCount(count($before) + 1)
            ->and($loop->await($preparing))->toBeTrue()
            ->and($painter->memory())->toBeNull();

        $whole = new CommandBuffer();
        $whole->paint(0xFFFF0000);
        $whole->finish();

        expect($loop->await($painter->submit($whole))->ok)->toBeTrue();

        $application->updateWindows();
        $first = WindowPicture::of($window->windowNumber());

        if (is_null($first)) {
            test()->markTestSkipped('The system captured no picture of the window: this process may not record the screen.');
        }

        // The same recording with a green rectangle over its top left quarter, and only that quarter named as changed.
        // A recording is drawn in points: the picture's pixels divided by the window's scale.
        $quarter = new Rect(0.0, 0.0, $geometry->width / $geometry->scale / 2, $geometry->height / $geometry->scale / 2);
        $changed = new CommandBuffer();
        $changed->paint(0xFFFF0000);
        $changed->fillRect($quarter->x, $quarter->y, $quarter->width, $quarter->height, 0xFF00FF00);
        $changed->finish();

        expect($loop->await($painter->submit($changed, $quarter))->ok)->toBeTrue();

        $application->updateWindows();
        $second = WindowPicture::of($window->windowNumber());
        $red = fn (int $rgb): bool => (($rgb >> 16) > 180) && ((($rgb >> 8) & 0xFF) < 90) && (($rgb & 0xFF) < 90);
        $green = fn (int $rgb): bool => ((($rgb >> 8) & 0xFF) > 180) && (($rgb >> 16) < 90) && (($rgb & 0xFF) < 90);

        // A display's colour profile may move a channel a little: each place is red or green, by a wide margin.
        expect($red($first->at(0.25, 0.25)))->toBeTrue(sprintf('The whole frame showed 0x%06X at its top left.', $first->at(0.25, 0.25)))
            ->and($red($first->at(0.75, 0.75)))->toBeTrue(sprintf('The whole frame showed 0x%06X at its bottom right.', $first->at(0.75, 0.75)))
            ->and($second)->not->toBeNull()
            ->and($green($second->at(0.25, 0.25)))->toBeTrue(sprintf('The changed frame showed 0x%06X where it changed.', $second->at(0.25, 0.25)))
            // What the whole frame painted is still there, where the second frame changed nothing.
            ->and($red($second->at(0.75, 0.75)))->toBeTrue(sprintf('The changed frame showed 0x%06X where it changed nothing.', $second->at(0.75, 0.75)));

        expect($loop->await($painter->releasing()))->toBeTrue()
            ->and($layers())->toBe($before)
            ->and($log->warnings())->toBe([]);
    } finally {
        $router->shutdown();
        $surface->detach($host_side);
        $surface->release($host_side);
        $window->close();
        $painting->takeOffline();
        ShaderCompiling::close();
    }
});
