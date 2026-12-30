<?php

namespace Jovian\Graphics\Metal\Painting;

use CALayer;
use CAMetalLayer;
use CATransaction;
use CAAutoresizingMask;
use Surface\Contracts\Painting\OffersCompute;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Painting\PaintingLibraryConnectionBridge;
use Jovian\Graphics\Metal\Providers\MetalServiceProvider;
use Surface\Contracts\Painting\Painter as PainterContract;

class MetalPaintingBridge extends PaintingLibraryConnectionBridge implements OffersCompute
{
    /** @var array<int, array{layer: CAMetalLayer, host: int, joined: bool}> what this side readied, by the Metal layer's address */
    private array $readied = [];

    /**
     * Makes the Metal layer a painter draws on here, on the thread that owns the window, and joins it
     * to the layer the handle leads to at that layer's bounds, resized with it, at the window's scale.
     * A host that is itself a Metal layer is used as it is. The painter is handed the Metal layer,
     * which it finds ready and neither makes nor joins on its own thread.
     *
     * A handle that leads to no layer is answered as it was handed: the painter says why it cannot
     * draw there as it is prepared.
     */
    public function readySurface(NativeHandle $handle, SurfaceGeometry $geometry): NativeHandle
    {
        [$host] = MetalHost::layer($handle);

        if (is_null($host)) {
            return $handle;
        }

        $address = $host->pointer();
        $kept = null;

        foreach ($this->readied as $readied) {
            if (($readied['host'] === $address) || ($readied['layer']->pointer() === $address)) {
                $kept = $readied;
            }
        }

        if (is_null($kept)) {
            $joined = !$host->isKindOfClass('CAMetalLayer');
            $kept = ['layer' => $joined ? CAMetalLayer::layer() : CAMetalLayer::fromPointer($address), 'host' => $address, 'joined' => $joined];
            $this->readied[$kept['layer']->pointer()] = $kept;
        }

        CATransaction::begin();

        if ($kept['joined']) {
            $sublayer = CALayer::fromPointer($kept['layer']->pointer());
            $sublayer->setFrame($host->bounds());
            $sublayer->setAutoresizingMask(CAAutoresizingMask::WIDTH_SIZABLE->value | CAAutoresizingMask::HEIGHT_SIZABLE->value);

            if (!in_array($sublayer->pointer(), array_map(fn (CALayer $layer) => $layer->pointer(), $host->sublayers()), true)) {
                $host->addSublayer($sublayer);
            }
        }

        $kept['layer']->setContentsScale($geometry->scale);
        CATransaction::commit();

        return new NativeHandle(NativeHandleKind::COCOA_LAYER, $kept['layer']->pointer());
    }

    /**
     * Takes the Metal layer this side joined out of its host. A host that was itself a Metal layer is
     * left as it is.
     */
    public function leaveSurface(NativeHandle $readied): void
    {
        $kept = $this->readied[$readied->address] ?? null;

        if (is_null($kept)) {
            return;
        }

        unset($this->readied[$readied->address]);

        if ($kept['joined']) {
            CATransaction::begin();
            CALayer::fromPointer($kept['layer']->pointer())->removeFromSuperlayer();
            CATransaction::commit();
        }
    }

    public function bringOnline(): bool
    {
        /** @var MetalPaintingAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('Metal painting library is not available: ext-metal and ext-appkit must both be loaded.');

            return false;
        }

        if ($this->occupied()) {
            return true;
        }

        if (!$api->open()) {
            $this->logFailure('Metal painting library is not available: this machine has no Metal device.');

            return false;
        }

        return $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->paintersPrepared()) {
            $this->logFailure('Metal painting library refused to go offline: a painter still holds a target.');

            return false;
        }

        /** @var MetalPaintingAPI $api */
        $api = $this->api;
        $api->close();
        $this->occupy(false);

        return true;
    }

    /**
     * A Metal device and its drawables are used from any thread, and a painter changes layers only
     * inside a transaction of its own, so its painters may run on a thread of their own.
     */
    public function leavesMainThread(): bool
    {
        return true;
    }

    /**
     * A layer's address means nothing in another process.
     */
    public function leavesProcess(): bool
    {
        return false;
    }

    public static function paintingSideProviders(): array
    {
        return [MetalServiceProvider::class];
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new MetalPaintingAPI();
    }

    protected function factoryPainter(string $name): ?PainterContract
    {
        /** @var MetalPaintingAPI $api */
        $api = $this->api;
        $language = (string) ($this->app['config']['painting.libraries.metal.language'] ?? 'msl');

        return new MetalPainter($name, $this, $api, $language);
    }
}
