<?php

namespace Jovian\Graphics\Metal\Painting;

use MTLTexture;
use MTLPixelFormat;

/**
 * A target of a caller's own shape: a texture for each colour a draw writes, the textures they
 * resolve into when the target has four samples, which are what is read, and one texture holding
 * its stencil and, when the shape has depth, its depth.
 */
final readonly class MetalShapedTarget
{
    /**
     * @param list<MTLPixelFormat> $formats one for each colour
     * @param list<MTLTexture> $colours what a pass draws into
     * @param list<MTLTexture> $read what a later draw reads: the colours themselves with one sample
     */
    public function __construct(
        public int $width,
        public int $height,
        public int $samples,
        public array $formats,
        public array $colours,
        public array $read,
        public MTLTexture $stencil,
        public bool $depth,
    ) {}
}
