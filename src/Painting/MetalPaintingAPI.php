<?php

namespace Jovian\Graphics\Metal\Painting;

use MTLDevice;
use MTLCommandQueue;
use Surface\Painting\PaintingAPI;

/**
 * The system's default Metal device and the one command queue its painters share.
 */
class MetalPaintingAPI extends PaintingAPI
{
    private ?MTLDevice $device = null;

    private ?MTLCommandQueue $queue = null;

    /**
     * A layer on a window is a QuartzCore object ext-appkit reaches, so both extensions are needed.
     */
    public function available(): bool
    {
        return extension_loaded('metal') && extension_loaded('appkit');
    }

    /**
     * Makes the device and its queue once; false when the machine has no Metal device.
     */
    public function open(): bool
    {
        if (is_null($this->device)) {
            $this->device = MTLCreateSystemDefaultDevice();
            $this->queue = $this->device?->newCommandQueue();
        }

        return !is_null($this->queue);
    }

    public function close(): void
    {
        $this->queue = null;
        $this->device = null;
    }

    public function device(): ?MTLDevice
    {
        return $this->device;
    }

    public function queue(): ?MTLCommandQueue
    {
        return $this->queue;
    }
}
