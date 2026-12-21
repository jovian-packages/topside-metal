<?php

namespace Jovian\Graphics\Metal\Painting;

use MTLTexture;
use CAMetalLayer;

/**
 * What a painter draws into: 4-sample colour and stencil kept between passes, and the colour they
 * resolve into, which is what is sampled, copied, shown and read. A target on a window holds the
 * layer its frames are shown on.
 */
final readonly class MetalTarget
{
    public function __construct(
        public int $width,
        public int $height,
        public MTLTexture $colour,
        public MTLTexture $stencil,
        public MTLTexture $resolved,
        public ?CAMetalLayer $layer = null,
        public int $host = 0,
    ) {}
}
