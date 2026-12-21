<?php

use Surface\Drawing\CommandBuffer;
use Surface\Painting\Testing\SceneLog;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Shading\ShaderCompiling;
use Surface\Painting\Routing\RoutedSurfaceHost;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Drawing\SurfaceGeometry;

require_once dirname(__DIR__).'/Fixtures/scene-check.php';

// Run this file alone. The default suite is offscreen.
it('shows frames on a window and leaves its layer as it found it', function () {
    $log = new SceneLog();
    $app = makeMetalApp($log);
    $painting = $app['painting-bridge:metal'];
    expect($painting->bringOnline())->toBeTrue();

    $application = NSApplication::sharedApplication();
    $application->setActivationPolicy(NSApplicationActivationPolicy::REGULAR);
    $application->finishLaunching();
    $window = NSWindow::initWithContentRectStyleMaskBackingDefer(
        new NSRect(0, 0, 320, 240), NSWindowStyleMask::TITLED, NSBackingStoreType::BUFFERED, false,
    );
    $window->setReleasedWhenClosed(false);
    $target = new RoutedSurfaceHost($painting);
    $surface = $target->drawingSurface();
    $painter = $painting->painter('main');

    try {
        $view = $window->contentView();
        $view->setWantsLayer(true);
        $window->orderFront(null);
        $application->updateWindows();
        $host = $view->layer();
        $pixels = $view->convertRectToBacking($view->bounds());
        $geometry = new SurfaceGeometry((int) round($pixels->width), (int) round($pixels->height), $window->backingScaleFactor());
        $handle = new NativeHandle(NativeHandleKind::COCOA_LAYER, $host->pointer());
        $layers = static fn () => array_map(static fn ($layer) => $layer->pointer(), $host->sublayers());
        $before = $layers();

        expect($window->isVisible())->toBeTrue()
            ->and($target->place($geometry, $handle))->toBeTrue()
            ->and($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->prepareOn($surface))->toBeTrue()
            ->and($layers())->toHaveCount(count($before) + 1);

        foreach ([0xFFFFCC00, 0xFF00CCFF] as $color) {
            $frame = new CommandBuffer();
            $frame->paint(0xFF112233);
            $frame->fillRect(40.0, 40.0, 120.0, 80.0, $color);
            $frame->finish();
            expect($painter->render($frame))->toBeTrue();
        }

        expect($painter->memory())->toBeNull();
        $painter->release();

        expect($layers())->toBe($before)
            ->and($log->warnings())->toBe([]);
    } finally {
        $painter->release();
        $surface->detach($target);
        $surface->release($target);
        $window->close();
        $painting->takeOffline();
        ShaderCompiling::close();
    }
});
