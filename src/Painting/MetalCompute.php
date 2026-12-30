<?php

namespace Jovian\Graphics\Metal\Painting;

use MTLSize;
use MTLComputePipelineState;

/**
 * A compute stage Metal made a pipeline of, and how many times it runs in each group, which Metal is
 * told as it is run.
 */
final readonly class MetalCompute
{
    public function __construct(
        public MTLComputePipelineState $state,
        public MTLSize $group,
    ) {}
}
