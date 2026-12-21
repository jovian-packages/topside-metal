<?php

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use Surface\Contracts\Painting\Painter;
use Surface\Painting\PaintingLibraryConnectionBridge;

/** Supplies the reference frame and the white text masks requested by ShaderPainter. */
final class TextBridge extends PaintingLibraryConnectionBridge
{
    public static function paintingSideProviders(): array
    {
        return [SceneProvider::class];
    }

    protected function wireAPILibrary(): void
    {
        // The fixture calls ext-blend2d directly.
    }

    public function bringOnline(): bool
    {
        return $this->occupy(extension_loaded('blend2d'));
    }

    public function takeOffline(): bool
    {
        if ($this->paintersPrepared()) {
            return false;
        }

        $this->occupy(false);

        return true;
    }

    protected function factoryPainter(string $name): Painter
    {
        return new TextPainter();
    }
}
