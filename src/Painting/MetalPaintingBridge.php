<?php

namespace Jovian\Graphics\Metal\Painting;

use Surface\Painting\PaintingLibraryConnectionBridge;
use Jovian\Graphics\Metal\Providers\MetalServiceProvider;
use Surface\Contracts\Painting\Painter as PainterContract;

class MetalPaintingBridge extends PaintingLibraryConnectionBridge
{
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
