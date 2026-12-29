<?php

declare(strict_types=1);

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use Surface\Contracts\Painting\Painter;
use Surface\Contracts\Painting\PaintingDrawer;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Painting\Shading\Mesh;
use Surface\Contracts\Painting\Shading\Target;
use Surface\Contracts\Painting\Shading\DrawsMeshes;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\TargetShape;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\TextureBinding;
use Surface\Contracts\Painting\Shading\VertexAttribute;

/**
 * A drawer for tests, made where the painter runs. Told "make", it makes a 32 by 20 target with one
 * sample and a quad over the whole of whatever it is drawn into. Drawing, it paints the target blue
 * with its left 15 pixels red, then shows it over the whole frame with the "tint" shader, read
 * hard-edged.
 */
final class TargetDrawer implements PaintingDrawer
{
    /** @var array<string, array{0: Target, 1: Mesh}> */
    private array $made = [];

    public function draw(Painter $painter, string $values): void
    {
        [$target, $quad] = $this->made[$painter->name] ?? [null, null];

        if (!($painter instanceof DrawsMeshes) || is_null($target)) {
            return;
        }

        $painter->into($target, function () use ($painter): void {
            $painter->paint(0xFF0000FF);
            $painter->fillRect(0.0, 0.0, 15.0, 20.0, 0xFFFF0000);
        });
        $painter->draw('tint', $quad, 6, 1, pack('g4', 1.0, 1.0, 1.0, 1.0), [1 => new TextureBinding($target->color(), ImageFilter::NEAREST)]);
    }

    public function told(Painter $painter, string $message): string
    {
        if (($message !== 'make') || !($painter instanceof DrawsMeshes)) {
            return 'refused';
        }

        $target = $painter->target(new TargetShape(32, 20, samples: 1));
        // The whole of clip space, reading the whole texture with its first row at the top.
        $down = $painter->clipSpace()->y_down;
        $at = fn (float $x, float $y): string => pack('g4', $x * 2.0 - 1.0, $down ? ($y * 2.0 - 1.0) : (1.0 - $y * 2.0), $x, $y);
        $quad = $painter->mesh(
            $at(0, 0).$at(1, 0).$at(0, 1).$at(0, 1).$at(1, 0).$at(1, 1),
            new VertexLayout(16, VertexStep::VERTEX, new VertexAttribute(0, VertexFormat::FLOAT_2, 0), new VertexAttribute(1, VertexFormat::FLOAT_2, 8)),
        );

        if (is_null($target) || is_null($quad)) {
            return 'refused';
        }

        $this->made[$painter->name] = [$target, $quad];

        return "made:{$target->width()}x{$target->height()}";
    }

    public function released(Painter $painter): void
    {
        unset($this->made[$painter->name]);
    }
}
