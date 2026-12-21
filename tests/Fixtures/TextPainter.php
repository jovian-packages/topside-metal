<?php

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use LogicException;
use RuntimeException;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Source;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\GlyphRun;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\RecordedCommands;
use Surface\Contracts\Painting\Painter;
use Surface\Contracts\Painting\PaintingStatus;
use Surface\Contracts\Painting\PaintsMemory;

/** Only the commands SceneCheck and DrawsTextFromMasks send to the text library. */
final class TextPainter implements Painter, PaintsMemory
{
    private ?SurfaceGeometry $geometry = null;
    private ?PixelMemory $memory = null;
    private ?\BLImageCore $image = null;
    private ?\BLContextCore $context = null;
    private bool $ownsMemory = false;

    public function prepare(SurfaceGeometry $geometry, PixelFormat $format = PixelFormat::ARGB8888, ?PixelMemory $into = null): bool
    {
        $this->release();
        if ($format !== PixelFormat::ARGB8888) {
            return false;
        }

        $pitch = $geometry->width * 4;
        $this->geometry = $geometry;
        $this->ownsMemory = is_null($into);
        $this->memory = $into ?? new PixelMemory(posi_mem_alloc($pitch * $geometry->height), $pitch);
        $address = $this->memory->address;
        $image = new \BLImageCore();
        if (bl_image_init_as_from_data($image, $geometry->width, $geometry->height, BL_FORMAT_PRGB32,
            $address, $this->memory->pitch, BL_DATA_ACCESS_MODE_RW) !== BL_SUCCESS) {
            $this->release();

            return false;
        }
        $this->image = $image;

        return true;
    }

    public function begin(Rect ...$changed): bool
    {
        $context = new \BLContextCore();
        if (!$this->image || bl_context_init_as($context, $this->image, null) !== BL_SUCCESS) {
            return false;
        }
        $this->context = $context;
        self::check(bl_context_clear_all($context));

        return true;
    }

    public function end(): bool
    {
        $result = bl_context_end($this->context);
        bl_context_destroy($this->context);
        $this->context = null;

        return $result === BL_SUCCESS;
    }

    public function render(RecordedCommands $buffer, Rect ...$changed): bool
    {
        if (!$this->begin(...$changed)) {
            return false;
        }

        try {
            $buffer->play($this);
        } finally {
            $ok = $this->end();
        }

        return $ok;
    }

    public function release(): static
    {
        if ($this->context) {
            $this->end();
        }
        if ($this->image) {
            bl_image_destroy($this->image);
            $this->image = null;
        }
        if ($this->ownsMemory && $this->memory) {
            posi_mem_free($this->memory->address);
        }
        $this->memory = null;
        $this->geometry = null;

        return $this;
    }

    public function paint(int|Source $source, BlendMode $blend = BlendMode::NORMAL): void
    {
        self::check(bl_context_fill_all_rgba32($this->context, $source));
    }

    public function transform(Matrix $matrix): void
    {
        $native = new \BLMatrix2D($matrix->xx, $matrix->yx, $matrix->xy, $matrix->yy, $matrix->x0, $matrix->y0);
        self::check(bl_context_apply_transform_op($this->context, BL_TRANSFORM_OP_TRANSFORM, $native));
    }

    public function glyphs(GlyphRun $run, float $x, float $y, int|Source $source, BlendMode $blend = BlendMode::NORMAL): void
    {
        $glyphs = new \BLGlyphRun(
            glyph_data: $run->glyphs(), placement_data: $run->positions(), size: $run->count(),
            placement_type: $run->placement(), glyph_advance: $run->glyphStride(), placement_advance: $run->positionStride(),
        );
        TextLine::withFont($run->font(), $run->size(), function ($font) use ($glyphs, $source, $x, $y) {
            self::check(bl_context_fill_glyph_run_d_rgba32($this->context, new \BLPoint($x, $y), $font, $glyphs, $source));
        });
    }

    private static function check(int $result): void
    {
        if ($result !== BL_SUCCESS) {
            throw new RuntimeException("Blend2D returned {$result} drawing the reference text.");
        }
    }

    public function status(): PaintingStatus
    {
        return $this->context ? PaintingStatus::PAINTING : ($this->image ? PaintingStatus::READY : PaintingStatus::UNPREPARED);
    }

    public function memory(): ?PixelMemory { return $this->memory; }
    public function geometry(): ?SurfaceGeometry { return $this->geometry; }
    public function formats(): array { return [PixelFormat::ARGB8888]; }
    public function repainted(): array { return []; }

    // Refuse unexpected commands rather than silently omitting them from the reference.
    public function fillRect(...$args): void { throw new LogicException(__METHOD__); }
    public function fill(...$args): void { throw new LogicException(__METHOD__); }
    public function stroke(...$args): void { throw new LogicException(__METHOD__); }
    public function drawImage(...$args): void { throw new LogicException(__METHOD__); }
    public function mask(...$args): void { throw new LogicException(__METHOD__); }
    public function drawBuffer(...$args): void { throw new LogicException(__METHOD__); }
    public function save(): void { throw new LogicException(__METHOD__); }
    public function restore(): void { throw new LogicException(__METHOD__); }
    public function clipRect(...$args): void { throw new LogicException(__METHOD__); }
    public function clipPath(...$args): void { throw new LogicException(__METHOD__); }
    public function beginLayer(...$args): void { throw new LogicException(__METHOD__); }
    public function endLayer(): void { throw new LogicException(__METHOD__); }
}
