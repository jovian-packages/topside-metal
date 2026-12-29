<?php

declare(strict_types=1);

namespace Jovian\Graphics\Metal\Tests\Fixtures;

use Surface\Contracts\Painting\Painter;
use Surface\Contracts\Painting\PaintingDrawer;
use Surface\Contracts\Painting\Shading\Mesh;
use Surface\Contracts\Painting\Shading\DrawsMeshes;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\VertexAttribute;

/**
 * A drawer for tests, made where the painter runs. Told "upload", it makes one mesh with the
 * painter it is handed: a blue square over pixels 16 to 48 of a 64 by 64 picture. Drawing, it
 * draws that mesh with the "solid-mesh" shader. It keeps each mesh by its painter's name.
 */
final class MeshDrawer implements PaintingDrawer
{
    /** @var array<string, Mesh> */
    private array $meshes = [];

    public function draw(Painter $painter, string $values): void
    {
        $mesh = $this->meshes[$painter->name] ?? null;

        if (($painter instanceof DrawsMeshes) && !is_null($mesh)) {
            $painter->draw('solid-mesh', $mesh, 6);
        }
    }

    public function told(Painter $painter, string $message): string
    {
        if (($message !== 'upload') || !($painter instanceof DrawsMeshes)) {
            return 'refused';
        }

        $space = $painter->clipSpace();
        $at = fn (float $x, float $y): string => pack(
            'g3C4',
            $x / 32.0 - 1.0,
            $space->y_down ? ($y / 32.0 - 1.0) : (1.0 - $y / 32.0),
            0.5,
            0,
            0,
            255,
            255,
        );
        $mesh = $painter->mesh(
            $at(16, 16).$at(48, 16).$at(16, 48).$at(16, 48).$at(48, 16).$at(48, 48),
            new VertexLayout(
                16,
                VertexStep::VERTEX,
                new VertexAttribute(0, VertexFormat::FLOAT_3, 0),
                new VertexAttribute(1, VertexFormat::UBYTE_4_NORMALIZED, 12),
            ),
        );

        if (is_null($mesh)) {
            return 'refused';
        }

        $this->meshes[$painter->name] = $mesh;

        return 'uploaded:'.$mesh->count();
    }

    public function released(Painter $painter): void
    {
        unset($this->meshes[$painter->name]);
    }
}
