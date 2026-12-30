<?php

namespace Jovian\Graphics\Metal\Painting;

use MTLBuffer;
use MTLCommandBuffer;

/**
 * A buffer being read back: the commands that copy it, and the buffer the CPU sees that they copy it into.
 */
final readonly class MetalRead
{
    public function __construct(
        public MTLCommandBuffer $commands,
        public MTLBuffer $into,
        public int $bytes,
    ) {}
}
