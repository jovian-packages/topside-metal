<?php

namespace Jovian\Graphics\Metal\Painting;

use MTLFunction;

/**
 * A vertex and a fragment stage Metal compiled, which pipelines are made from.
 */
final readonly class MetalProgram
{
    public function __construct(
        public MTLFunction $vertex,
        public MTLFunction $fragment,
    ) {}
}
