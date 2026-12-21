<?php

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use BLFontCore;
use BLFontFaceCore;
use BLGlyphBufferCore;
use BLGlyphRun;
use Closure;
use RuntimeException;
use Surface\Contracts\Drawing\Commands\FontSource;
use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Fonts\SetLine;

/** Own the glyphs and placements until both the reference and Metal have finished reading them. */
final readonly class TextLine implements SetLine
{
    private BLGlyphBufferCore $buffer;
    private BLGlyphRun $run;
    private float $advance;
    private float $ascent;
    private float $descent;

    public function __construct(private FontSource $font, private float $size, string $text)
    {
        $this->buffer = new BLGlyphBufferCore();
        bl_glyph_buffer_init($this->buffer);
        self::withFont($font, $size, function (BLFontCore $native) use ($text) {
            if (bl_glyph_buffer_set_text($this->buffer, $text, strlen($text), BL_TEXT_ENCODING_UTF8) !== BL_SUCCESS
                || bl_font_shape($native, $this->buffer) !== BL_SUCCESS
                || bl_font_get_text_metrics($native, $this->buffer, $line) !== BL_SUCCESS
                || bl_font_get_metrics($native, $face) !== BL_SUCCESS) {
                throw new RuntimeException('Blend2D could not shape the reference text.');
            }
            $this->run = bl_glyph_buffer_get_glyph_run($this->buffer);
            $this->advance = $line->advance->x;
            $this->ascent = $face->ascent;
            $this->descent = $face->descent;
        });
    }

    public static function withFont(FontSource $source, float $size, Closure $draw): void
    {
        $face = new BLFontFaceCore();
        $font = new BLFontCore();
        bl_font_face_init($face);
        bl_font_init($font);
        try {
            if (bl_font_face_create_from_file($face, $source->file, 0) !== BL_SUCCESS
                || bl_font_create_from_face($font, $face, $size) !== BL_SUCCESS) {
                throw new RuntimeException("Blend2D could not open [{$source->file}].");
            }
            $draw($font);
        } finally {
            bl_font_destroy($font);
            bl_font_face_destroy($face);
        }
    }

    public function count(): int { return $this->run->size; }
    public function glyphs(): int { return $this->run->glyph_data; }
    public function glyphStride(): int { return $this->run->glyph_advance; }
    public function positions(): int { return $this->run->placement_data; }
    public function positionStride(): int { return $this->run->placement_advance; }
    public function placement(): int { return $this->run->placement_type; }
    public function size(): float { return $this->size; }
    public function font(): FontSource { return $this->font; }
    public function library(): string { return 'blend2d'; }
    public function text(): ?string { return null; }
    public function outline(): ?Path { return null; }
    public function advance(): float { return $this->advance; }
    public function ascent(): float { return $this->ascent; }
    public function descent(): float { return $this->descent; }
}
