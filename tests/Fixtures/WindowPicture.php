<?php

declare(strict_types=1);

namespace Jovian\Graphics\Metal\Tests\Fixtures;

/**
 * The picture the system holds of one window, read the way a person's screenshot is: macOS captures
 * a window by its number. Nothing here reads the painter's own memory, so what it answers is what
 * the window shows.
 */
final class WindowPicture
{
    /** @param \GdImage $image */
    private function __construct(
        private readonly object $image,
        public readonly int $width,
        public readonly int $height,
    ) {}

    /**
     * The window's picture, without its shadow; null when the system captured nothing, as it does
     * for a process that has not been allowed to record the screen.
     */
    public static function of(int $window_number): ?self
    {
        $file = sys_get_temp_dir().'/topside-metal-window-'.bin2hex(random_bytes(6)).'.png';
        exec('/usr/sbin/screencapture -x -o -l '.escapeshellarg((string) $window_number).' '.escapeshellarg($file).' 2>/dev/null');
        $image = is_file($file) ? @imagecreatefrompng($file) : false;
        @unlink($file);

        return ($image === false) ? null : new self($image, imagesx($image), imagesy($image));
    }

    /**
     * The colour at a place given as fractions of the picture's width and height, as 0xRRGGBB.
     */
    public function at(float $across, float $down): int
    {
        $x = min($this->width - 1, max(0, (int) floor($across * $this->width)));
        $y = min($this->height - 1, max(0, (int) floor($down * $this->height)));

        return imagecolorat($this->image, $x, $y) & 0xFFFFFF;
    }
}
