<?php

use Surface\Drawing\CommandBuffer;
use Surface\Painting\Testing\BoxGlyphs;
use Surface\Painting\Testing\GlyphCheck;
use Surface\Painting\Testing\SceneLog;
use Surface\Painting\Testing\DataCheck;
use Surface\Painting\Testing\ComputeCheck;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Testing\MemoryImage;
use Surface\Contracts\Drawing\MemorySpan;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Painting\Testing\WatchedScript;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Painting\Shading\Shader;
use Surface\Contracts\Painting\Shading\Winding;
use Surface\Contracts\Painting\Shading\CullMode;
use Surface\Contracts\Painting\Shading\DrawState;
use Surface\Contracts\Painting\Shading\DataFormat;
use Surface\Contracts\Painting\Shading\ShaderSet;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\ShaderStage;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\IndexFormat;
use Surface\Contracts\Painting\Shading\DepthCompare;
use Surface\Contracts\Painting\Shading\TargetShape;
use Surface\Contracts\Painting\Shading\TextureFormat;
use Surface\Contracts\Painting\Shading\TextureBinding;
use Surface\Contracts\Painting\Shading\VertexAttribute;
use Surface\Painting\Shading\ShaderCompiling;
use Jovian\Graphics\Metal\Painting\MetalPaintingBridge;
use Surface\Contracts\Painting\Shading\PresentSync;
use Surface\Painting\Routing\RoutedSurfaceHost;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;

require_once dirname(__DIR__).'/Fixtures/scene-check.php';

afterEach(fn () => ShaderCompiling::close());

it('paints every shared scene offscreen with the reference role shaders', function () {
    $check = metalSceneCheck();
    $bridge = new MetalPaintingBridge(makeMetalApp($check->log()));
    expect($bridge->bringOnline())->toBeTrue();

    try {
        expect($check->painters($bridge))->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('draws text from the shapes of its glyphs, wherever a run is put and whatever it is drawn in', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalTextApp($log));
    expect($bridge->bringOnline())->toBeTrue();
    $painter = $bridge->painter('text');

    try {
        expect($painter->load((new BoxGlyphs())->glyphShaders()))->toBeTrue()
            ->and($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->prepare(GlyphCheck::geometry()))->toBeTrue()
            ->and(GlyphCheck::failures(fn (CommandBuffer $buffer) => $painter->render($buffer) ? $painter->memory() : null))->toBe([])
            ->and($log->warnings())->toBe([]);
    } finally {
        $painter->release();
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('draws text from the shapes of its glyphs on a painting thread', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/text-on-thread.php', [], 120.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe(['failures' => []], $run['output']);
})->skip(!extension_loaded('parallel'), 'A painting thread needs ext-parallel, which a thread-safe PHP loads.');

it('paints every shared scene on a painting thread, compiling the shaders there', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-scenes.php', ['thread'], 120.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe(['failures' => []], $run['output']);
})->skip(!extension_loaded('parallel'), 'A painting thread needs ext-parallel, which a thread-safe PHP loads.');

it('takes a shader set whole by promise on a painting thread, with the loop never held, and paints with it', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/taking-shaders.php', [], 120.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe([
            'taking_settled_at_return' => false,
            'tasks_ran_while_owed' => true,
            'taken' => true,
            'preparing_settled_at_return' => false,
            'frame_settled_at_return' => false,
            'prepared' => true,
            'frame' => ['ok' => true, 'error' => null],
            'rectangle' => 0xFFFF0000,
            'path' => 0xFF00FF00,
            'released' => true,
        ], $run['output']);
})->skip(!extension_loaded('parallel'), 'A painting thread needs ext-parallel, which a thread-safe PHP loads.');

it('draws a package\'s drawer on a painting thread, in order with the commands around it', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/drawer-on-thread.php', [], 120.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe([
            'uploading_settled_at_return' => false,
            'taken' => [true, true],
            'prepared' => true,
            'uploaded' => 'uploaded:6',
            'frame' => ['ok' => true, 'error' => null],
            // The rectangle under the drawer's square, the square, and the rectangle over it.
            'under' => 0xFFFF0000,
            'mesh' => 0xFF0000FF,
            'over' => 0xFF00FF00,
            'without' => ['ok' => true, 'error' => null],
            'unknown' => 0xFFFF0000,
            'released' => true,
        ], $run['output']);
})->skip(!extension_loaded('parallel'), 'A painting thread needs ext-parallel, which a thread-safe PHP loads.');

it('draws a caller\'s own shader by instance, with three textures and a capture of the frame so far', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    expect($bridge->bringOnline())->toBeTrue();

    $shaders = dirname(__DIR__).'/Fixtures/shaders';
    $tiles = new ShaderSet('door', new Shader('tiles', null, [
        new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents("{$shaders}/tiles.vert")),
        new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents("{$shaders}/tiles.frag")),
    ]));
    $target = posi_mem_alloc(64 * 64 * 4);
    $red = posi_mem_alloc(4);
    $green = posi_mem_alloc(4);
    posi_mem_write($red, pack('V', 0xFFFF0000));
    posi_mem_write($green, pack('V', 0xFF00FF00));
    $painter = $bridge->painter('door');

    try {
        expect($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->load($tiles))->toBeTrue()
            ->and($painter->prepare(new SurfaceGeometry(64, 64), PixelFormat::ARGB8888, new PixelMemory($target, 256)))->toBeTrue();

        // Three squares across the middle row, each 12 pixels wide: at x 16, 32 and 48.
        $layout = new VertexLayout(
            16,
            VertexStep::INSTANCE,
            new VertexAttribute(0, VertexFormat::FLOAT_2, 0),
            new VertexAttribute(1, VertexFormat::UBYTE_4_NORMALIZED, 8),
            new VertexAttribute(2, VertexFormat::UINT, 12),
        );
        $mesh = $painter->mesh(
            pack('g2C4V', -0.5, 0.0, 255, 255, 255, 255, 0)
            .pack('g2C4V', 0.0, 0.0, 255, 255, 255, 255, 1)
            .pack('g2C4V', 0.5, 0.0, 128, 128, 128, 255, 2),
            $layout,
        );

        expect($mesh)->not->toBeNull();

        $painter->begin();
        $painter->paint(0xFF0000FF);
        $behind = $painter->capture();
        $drawn = $painter->draw('tiles', $mesh, 4, 3, pack('g4', 0.1875, 0.1875, 0.0, 0.0), [
            1 => new MemoryImage(1, 1, PixelFormat::ARGB8888, new PixelMemory($red, 4)),
            2 => new MemoryImage(1, 1, PixelFormat::ARGB8888, new PixelMemory($green, 4)),
            3 => $behind,
        ]);
        $painter->end();

        $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($target, 4, ($y * 64 + $x) * 4))[1];

        expect($drawn)->toBeTrue()
            ->and($log->warnings())->toBe([])
            ->and($pixel(16, 32))->toBe(0xFFFF0000)
            ->and($pixel(32, 32))->toBe(0xFF00FF00)
            ->and($pixel(48, 32))->toBe(0xFF000080)
            ->and($pixel(24, 32))->toBe(0xFF0000FF)
            ->and($pixel(32, 8))->toBe(0xFF0000FF);
    } finally {
        $painter->release();
        posi_mem_free($target);
        posi_mem_free($red);
        posi_mem_free($green);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('paints every shared scene offscreen when the application asks for depth', function () {
    $check = metalSceneCheck();
    $app = makeMetalApp($check->log());
    $app['config']['painting.depth'] = true;
    $bridge = new MetalPaintingBridge($app);
    expect($bridge->bringOnline())->toBeTrue();

    try {
        expect($check->painters($bridge))->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('tests and writes depth, culls by facing, draws through indices, and takes a mesh from memory and writes over it', function () {
    $log = new SceneLog();
    $app = makeMetalApp($log);
    $app['config']['painting.depth'] = true;
    $bridge = new MetalPaintingBridge($app);
    expect($bridge->bringOnline())->toBeTrue();

    $shaders = dirname(__DIR__).'/Fixtures/shaders';
    $solids = new ShaderSet('solids', new Shader('solid-mesh', null, [
        new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents("{$shaders}/solid-mesh.vert")),
        new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents("{$shaders}/solid-mesh.frag")),
    ]));
    $target = posi_mem_alloc(64 * 64 * 4);
    $bytes = posi_mem_alloc(64);
    $painter = $bridge->painter('depth');

    try {
        expect($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->load($solids))->toBeTrue()
            ->and($painter->prepare(new SurfaceGeometry(64, 64), PixelFormat::ARGB8888, new PixelMemory($target, 256)))->toBeTrue();

        // A vertex at a pixel of the 64 by 64 picture, at a depth, in a colour: placed in the space the painter clips in.
        $space = $painter->clipSpace();
        $at = fn (float $x, float $y, float $z, int $red, int $green, int $blue): string => pack(
            'g3C4',
            $x / 32.0 - 1.0,
            $space->y_down ? ($y / 32.0 - 1.0) : (1.0 - $y / 32.0),
            $z,
            $red,
            $green,
            $blue,
            255,
        );
        $layout = new VertexLayout(
            16,
            VertexStep::VERTEX,
            new VertexAttribute(0, VertexFormat::FLOAT_3, 0),
            new VertexAttribute(1, VertexFormat::UBYTE_4_NORMALIZED, 12),
        );
        $square = fn (float $z, int $red, int $green, int $blue): string => $at(16, 16, $z, $red, $green, $blue).$at(48, 16, $z, $red, $green, $blue).$at(16, 48, $z, $red, $green, $blue)
            .$at(16, 48, $z, $red, $green, $blue).$at(48, 16, $z, $red, $green, $blue).$at(48, 48, $z, $red, $green, $blue);
        $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($target, 4, ($y * 64 + $x) * 4))[1];
        $frame = function (Closure $draws) use ($painter): void {
            $painter->begin();
            $painter->paint(0xFF0000FF);
            $draws();
            $painter->end();
        };

        expect($space->depth_from_zero)->toBeTrue();

        // Depth: a near red square and a far green one over the same pixels.
        $near = $painter->mesh($square(0.25, 255, 0, 0), $layout);
        $far = $painter->mesh($square(0.75, 0, 255, 0), $layout);
        $tested = new DrawState(DepthCompare::LESS, true);

        $frame(function () use ($painter, $near, $far, $tested): void {
            $painter->draw('solid-mesh', $far, 6, state: $tested);
            $painter->draw('solid-mesh', $near, 6, state: $tested);
        });
        $far_then_near = [$pixel(32, 32), $pixel(8, 8)];

        $frame(function () use ($painter, $near, $far, $tested): void {
            $painter->draw('solid-mesh', $near, 6, state: $tested);
            $painter->draw('solid-mesh', $far, 6, state: $tested);
        });
        $near_then_far = $pixel(32, 32);

        $frame(function () use ($painter, $near, $far): void {
            $painter->draw('solid-mesh', $near, 6);
            $painter->draw('solid-mesh', $far, 6);
        });
        $untested = $pixel(32, 32);

        expect($far_then_near)->toBe([0xFFFF0000, 0xFF0000FF])
            ->and($near_then_far)->toBe(0xFFFF0000)
            ->and($untested)->toBe(0xFF00FF00);

        // Facing: one triangle, its corners run counter-clockwise in the picture as it is shown, and then the other way.
        $counter = $painter->mesh($at(16, 48, 0.5, 255, 255, 255).$at(48, 48, 0.5, 255, 255, 255).$at(32, 16, 0.5, 255, 255, 255), $layout);
        $clockwise = $painter->mesh($at(16, 48, 0.5, 255, 255, 255).$at(32, 16, 0.5, 255, 255, 255).$at(48, 48, 0.5, 255, 255, 255), $layout);
        $facing = [];

        foreach ([
            'counter, back culled' => [$counter, new DrawState(cull: CullMode::BACK)],
            'clockwise, back culled' => [$clockwise, new DrawState(cull: CullMode::BACK)],
            'clockwise is front, back culled' => [$clockwise, new DrawState(cull: CullMode::BACK, front: Winding::CLOCKWISE)],
            'counter, front culled' => [$counter, new DrawState(cull: CullMode::FRONT)],
            'clockwise, nothing culled' => [$clockwise, new DrawState()],
        ] as $case => [$triangle, $state]) {
            $frame(fn () => $painter->draw('solid-mesh', $triangle, 3, state: $state));
            $facing[$case] = $pixel(32, 40);
        }

        expect($facing)->toBe([
            'counter, back culled' => 0xFFFFFFFF,
            'clockwise, back culled' => 0xFF0000FF,
            'clockwise is front, back culled' => 0xFFFFFFFF,
            'counter, front culled' => 0xFF0000FF,
            'clockwise, nothing culled' => 0xFFFFFFFF,
        ]);

        // Indices: four corners, and six indices that make two triangles of them.
        $corners = $painter->mesh($at(16, 16, 0.5, 255, 0, 0).$at(48, 16, 0.5, 255, 0, 0).$at(16, 48, 0.5, 255, 0, 0).$at(48, 48, 0.5, 255, 0, 0), $layout);
        $indices = $painter->indices(pack('v*', 0, 1, 2, 2, 1, 3), IndexFormat::UINT_16);

        $frame(fn () => $painter->draw('solid-mesh', $corners, 6, indices: $indices));
        $both = [$pixel(24, 24), $pixel(40, 40)];

        $frame(fn () => $painter->draw('solid-mesh', $corners, 3, indices: $indices, first: 3));
        $second = [$pixel(24, 24), $pixel(40, 40)];

        expect($both)->toBe([0xFFFF0000, 0xFFFF0000])
            ->and($second)->toBe([0xFF0000FF, 0xFFFF0000]);

        // Written over in place, from a string and then from memory; and a mesh made from memory.
        $green = $at(16, 16, 0.5, 0, 255, 0).$at(48, 16, 0.5, 0, 255, 0).$at(16, 48, 0.5, 0, 255, 0).$at(48, 48, 0.5, 0, 255, 0);

        expect($painter->update($corners, $green))->toBeTrue();
        $frame(fn () => $painter->draw('solid-mesh', $corners, 6, indices: $indices));
        $rewritten = $pixel(24, 24);

        posi_mem_write($bytes, $at(16, 16, 0.5, 255, 255, 0).$at(48, 16, 0.5, 255, 255, 0).$at(16, 48, 0.5, 255, 255, 0).$at(48, 48, 0.5, 255, 255, 0));
        $span = new MemorySpan($bytes, 64);

        expect($painter->update($corners, $span))->toBeTrue()
            ->and($painter->update($indices, pack('v*', 1, 3, 2), 3))->toBeTrue();
        $frame(fn () => $painter->draw('solid-mesh', $corners, 6, indices: $indices));
        $from_memory = [$pixel(24, 24), $pixel(40, 40)];

        $made_from_memory = $painter->mesh($span, $layout);
        $frame(fn () => $painter->draw('solid-mesh', $made_from_memory, 6, indices: $indices));
        $mesh_from_memory = $pixel(40, 40);

        expect($rewritten)->toBe(0xFF00FF00)
            ->and($from_memory)->toBe([0xFFFFFF00, 0xFFFFFF00])
            ->and($made_from_memory?->count())->toBe(4)
            ->and($mesh_from_memory)->toBe(0xFFFFFF00)
            ->and($log->warnings())->toBe([]);
    } finally {
        $painter->release();
        posi_mem_free($target);
        posi_mem_free($bytes);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('reads a texture hard-edged or smooth, as a draw binds it', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    expect($bridge->bringOnline())->toBeTrue();

    $shaders = dirname(__DIR__).'/Fixtures/shaders';
    $tiles = new ShaderSet('door', new Shader('tiles', null, [
        new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents("{$shaders}/tiles.vert")),
        new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents("{$shaders}/tiles.frag")),
    ]));
    $target = posi_mem_alloc(64 * 64 * 4);
    $texels = posi_mem_alloc(16);
    // Two columns: red on the left, green on the right, in both rows.
    posi_mem_write($texels, pack('V4', 0xFFFF0000, 0xFF00FF00, 0xFFFF0000, 0xFF00FF00));
    $image = new MemoryImage(2, 2, PixelFormat::ARGB8888, new PixelMemory($texels, 8));
    $painter = $bridge->painter('texels');

    try {
        expect($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->load($tiles))->toBeTrue()
            ->and($painter->prepare(new SurfaceGeometry(64, 64), PixelFormat::ARGB8888, new PixelMemory($target, 256)))->toBeTrue();

        // One square over the middle of the picture, 32 pixels a side, showing the whole image.
        $layout = new VertexLayout(
            16,
            VertexStep::INSTANCE,
            new VertexAttribute(0, VertexFormat::FLOAT_2, 0),
            new VertexAttribute(1, VertexFormat::UBYTE_4_NORMALIZED, 8),
            new VertexAttribute(2, VertexFormat::UINT, 12),
        );
        $mesh = $painter->mesh(pack('g2C4V', 0.0, 0.0, 255, 255, 255, 255, 0), $layout);
        $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($target, 4, ($y * 64 + $x) * 4))[1];
        $seen = [];

        foreach (['hard' => ImageFilter::NEAREST, 'smooth' => ImageFilter::BILINEAR] as $how => $filter) {
            $bound = new TextureBinding($image, $filter);
            $painter->begin();
            $painter->paint(0xFF0000FF);
            $painter->draw('tiles', $mesh, 4, 1, pack('g4', 0.5, 0.5, 0.0, 0.0), [1 => $bound, 2 => $bound, 3 => $bound]);
            $painter->end();
            // A pixel left of the middle, between the two columns' centres.
            $seen[$how] = $pixel(29, 32);
        }

        expect($seen['hard'])->toBe(0xFFFF0000)
            ->and($seen['smooth'])->not->toBe(0xFFFF0000)
            ->and($seen['smooth'])->not->toBe(0xFF00FF00)
            ->and($log->warnings())->toBe([]);
    } finally {
        $painter->release();
        posi_mem_free($target);
        posi_mem_free($texels);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('draws into targets of a caller\'s own shape: a size, two colours, depth that is read, a target kept, and values past one', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    expect($bridge->bringOnline())->toBeTrue();

    $shaders = dirname(__DIR__).'/Fixtures/shaders';
    $source = fn (ShaderStage $stage, string $file): ShaderSource => new ShaderSource('glsl', $stage, file_get_contents("{$shaders}/{$file}"));
    $own = new ShaderSet(
        'targets',
        new Shader('solid-mesh', null, [$source(ShaderStage::VERTEX, 'solid-mesh.vert'), $source(ShaderStage::FRAGMENT, 'solid-mesh.frag')]),
        new Shader('two-colours', null, [$source(ShaderStage::VERTEX, 'solid-mesh.vert'), $source(ShaderStage::FRAGMENT, 'two-colours.frag')]),
        new Shader('tint', null, [$source(ShaderStage::VERTEX, 'tint.vert'), $source(ShaderStage::FRAGMENT, 'tint.frag')]),
    );
    $memory = posi_mem_alloc(64 * 40 * 4);
    $texel = posi_mem_alloc(4);
    posi_mem_write($texel, pack('V', 0xFFFFFFFF));
    $white = new MemoryImage(1, 1, PixelFormat::ARGB8888, new PixelMemory($texel, 4));
    $painter = $bridge->painter('targets');

    try {
        // The application did not ask for depth in the frame: a target has depth of its own.
        expect($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->load($own))->toBeTrue()
            ->and($painter->prepare(new SurfaceGeometry(64, 40), PixelFormat::ARGB8888, new PixelMemory($memory, 256)))->toBeTrue();

        $down = $painter->clipSpace()->y_down;
        $place = fn (float $x, float $y): array => [$x * 2.0 - 1.0, $down ? ($y * 2.0 - 1.0) : (1.0 - $y * 2.0)];

        // A quad over part of whatever is drawn into, each side a fraction of it, reading the whole of a texture, first row at the top.
        $read = fn (float $x0, float $x1): string => implode('', array_map(
            fn (array $corner): string => pack('g4', ...$place($x0 + ($x1 - $x0) * $corner[0], $corner[1]), ...$corner),
            [[0.0, 0.0], [1.0, 0.0], [0.0, 1.0], [0.0, 1.0], [1.0, 0.0], [1.0, 1.0]],
        ));
        $reading = new VertexLayout(16, VertexStep::VERTEX, new VertexAttribute(0, VertexFormat::FLOAT_2, 0), new VertexAttribute(1, VertexFormat::FLOAT_2, 8));
        $whole = $painter->mesh($read(0.0, 1.0), $reading);
        $left_of_frame = $painter->mesh($read(0.0, 0.5), $reading);
        $right_of_frame = $painter->mesh($read(0.5, 1.0), $reading);

        // A coloured half of whatever is drawn into, at a depth.
        $half = fn (float $x0, float $x1, float $z, int $red, int $green, int $blue): string => implode('', array_map(
            fn (array $corner): string => pack('g3C4', ...$place($x0 + ($x1 - $x0) * $corner[0], $corner[1]), ...[$z, $red, $green, $blue, 255]),
            [[0.0, 0.0], [1.0, 0.0], [0.0, 1.0], [0.0, 1.0], [1.0, 0.0], [1.0, 1.0]],
        ));
        $solid = new VertexLayout(16, VertexStep::VERTEX, new VertexAttribute(0, VertexFormat::FLOAT_3, 0), new VertexAttribute(1, VertexFormat::UBYTE_4_NORMALIZED, 12));
        $red_left = $painter->mesh($half(0.0, 0.5, 0.25, 255, 0, 0), $solid);
        $green_right = $painter->mesh($half(0.5, 1.0, 0.75, 0, 255, 0), $solid);
        $green_whole = $painter->mesh($half(0.0, 1.0, 0.5, 0, 255, 0), $solid);

        $pixel = fn (int $x, int $y) => unpack('V', posi_mem_read($memory, 4, ($y * 64 + $x) * 4))[1];
        $channel = fn (int $pixel, int $shift): int => ($pixel >> $shift) & 0xFF;
        $ones = pack('g4', 1.0, 1.0, 1.0, 1.0);
        $show = fn ($mesh, $texture, ImageFilter $filter = ImageFilter::NEAREST, string $scale = '') => $painter->draw(
            'tint', $mesh, 6, 1, ($scale === '') ? $ones : $scale, [1 => new TextureBinding($texture, $filter)],
        );
        $frame = function (Closure $draws) use ($painter): void {
            $painter->begin();
            $painter->paint(0xFF000000);
            $draws();
            $painter->end();
        };

        // A size: 32 by 20, blue with its left 15 pixels red, shown over a frame twice its size.
        $small = $painter->target(new TargetShape(32, 20, samples: 1));
        $seen = [];

        foreach (['hard' => ImageFilter::NEAREST, 'smooth' => ImageFilter::BILINEAR] as $how => $filter) {
            $frame(function () use ($painter, $small, $show, $whole, $filter): void {
                $painter->into($small, function () use ($painter): void {
                    $painter->paint(0xFF0000FF);
                    $painter->fillRect(0.0, 0.0, 15.0, 20.0, 0xFFFF0000);
                });
                $show($whole, $small->color(), $filter);
            });
            $seen[$how] = [$pixel(29, 20), $pixel(30, 20)];
        }

        expect($small?->width())->toBe(32)
            ->and($seen['hard'])->toBe([0xFFFF0000, 0xFF0000FF])
            ->and($seen['smooth'][1])->not->toBe(0xFF0000FF)
            ->and($seen['smooth'][1])->not->toBe(0xFFFF0000);

        // Two colours written by one draw, each in its own texture: the second holds one channel.
        $pair = $painter->target(new TargetShape(16, 16, [TextureFormat::BGRA_8, TextureFormat::R_8], samples: 1));

        $frame(function () use ($painter, $pair, $show, $green_whole, $left_of_frame, $right_of_frame): void {
            $painter->into($pair, fn () => $painter->draw('two-colours', $green_whole, 6));
            $show($left_of_frame, $pair->color(0));
            $show($right_of_frame, $pair->color(1));
        });
        $first = $pixel(16, 20);
        $second = $pixel(48, 20);

        expect($first)->toBe(0xFF00FF00)
            ->and($channel($second, 16))->toBeGreaterThanOrEqual(127)
            ->and($channel($second, 16))->toBeLessThanOrEqual(128)
            ->and($second & 0xFFFF)->toBe(0);

        // Depth written in one pass and read in the next: a near half, a far half, and the far value where nothing was drawn.
        $deep = $painter->target(new TargetShape(16, 16, depth: true, reads_depth: true, samples: 1));
        $tested = new DrawState(DepthCompare::LESS, true);

        $frame(function () use ($painter, $deep, $show, $red_left, $whole, $tested): void {
            $painter->into($deep, fn () => $painter->draw('solid-mesh', $red_left, 6, state: $tested));
            $show($whole, $deep->depth());
        });
        $near = $channel($pixel(16, 20), 16);
        $untouched = $channel($pixel(48, 20), 16);

        $frame(function () use ($painter, $deep, $show, $green_right, $whole, $tested): void {
            $painter->into($deep, fn () => $painter->draw('solid-mesh', $green_right, 6, state: $tested));
            $show($whole, $deep->depth());
        });
        $far = $channel($pixel(48, 20), 16);

        expect($deep?->depth())->not->toBeNull()
            ->and($near)->toBeGreaterThanOrEqual(63)->toBeLessThanOrEqual(65)
            ->and($far)->toBeGreaterThanOrEqual(190)->toBeLessThanOrEqual(192)
            ->and($untouched)->toBe(255);

        // A target entered twice: kept, it holds both draws; not kept, only the second. Four samples, as the frame has.
        $kept = $painter->target(new TargetShape(16, 16));
        $held = [];

        foreach (['kept' => true, 'cleared' => false] as $how => $keeps) {
            $frame(function () use ($painter, $kept, $show, $red_left, $green_right, $whole, $keeps): void {
                $painter->into($kept, fn () => $painter->draw('solid-mesh', $red_left, 6));
                $painter->into($kept, fn () => $painter->draw('solid-mesh', $green_right, 6), $keeps);
                $show($whole, $kept->color());
            });
            $held[$how] = [$pixel(16, 20), $pixel(48, 20)];
        }

        expect($held['kept'])->toBe([0xFFFF0000, 0xFF00FF00])
            ->and($held['cleared'])->toBe([0xFF000000, 0xFF00FF00]);

        // Values past one: twice white, halved by a second pass. Sixteen-bit floats keep the two; eight bits hold it at one.
        $doubled = pack('g4', 2.0, 2.0, 2.0, 2.0);
        $halved = pack('g4', 0.5, 0.5, 0.5, 0.5);
        $through = [];

        foreach (['floats' => TextureFormat::RGBA_16_FLOAT, 'bytes' => TextureFormat::BGRA_8] as $how => $format) {
            $wide = $painter->target(new TargetShape(16, 16, [$format], samples: 1));
            $frame(function () use ($painter, $wide, $show, $whole, $white, $doubled, $halved): void {
                $painter->into($wide, fn () => $show($whole, $white, ImageFilter::NEAREST, $doubled));
                $show($whole, $wide->color(), ImageFilter::NEAREST, $halved);
            });
            $through[$how] = $pixel(32, 20);
        }

        expect($through['floats'])->toBe(0xFFFFFFFF)
            ->and($channel($through['bytes'], 16))->toBeGreaterThanOrEqual(127)->toBeLessThanOrEqual(128)
            ->and($log->warnings())->toBe([]);

        // What the library cannot make is refused, with the reason logged.
        expect($painter->target(new TargetShape(16, 16, [TextureFormat::BGRA_8, TextureFormat::R_8])))->toBeNull()
            ->and($painter->target(new TargetShape(16385, 16, samples: 1)))->toBeNull()
            ->and(implode(' ', $log->warnings()))->toContain('more than one colour has one sample')
            ->and(implode(' ', $log->warnings()))->toContain('at most 16384 pixels a side');
    } finally {
        $painter->release();
        posi_mem_free($memory);
        posi_mem_free($texel);
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('draws into a target of a drawer\'s own on a painting thread and shows it hard-edged at twice its size', function () {
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/targets-on-thread.php', [], 120.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe([
            'taken' => [true, true],
            'prepared' => true,
            'made' => 'made:32x20',
            'frame' => ['ok' => true, 'error' => null],
            // The target's red left 15 pixels end at the frame's thirtieth; the rest is its blue.
            'pixels' => [0xFFFF0000, 0xFFFF0000, 0xFF0000FF, 0xFF0000FF],
            'released' => true,
        ], $run['output']);
})->skip(!extension_loaded('parallel'), 'A painting thread needs ext-parallel, which a thread-safe PHP loads.');

it('shows its frames on a layer synced or at once, as it is asked, and refuses to keep only the newest', function () {
    $log = new SceneLog();
    $app = makeMetalApp($log);
    $bridge = $app['painting-bridge:metal'];
    expect($bridge->bringOnline())->toBeTrue();

    // A layer in no window: the painter joins its own Metal layer to it, and nothing is shown.
    $host = CALayer::layer();
    $target = new RoutedSurfaceHost($bridge);
    $surface = $target->drawingSurface();
    $painter = $bridge->painter('main');
    $joined = static fn (): ?CAMetalLayer => CAMetalLayer::fromPointer($host->sublayers()[0]->pointer());

    try {
        expect($target->place(new SurfaceGeometry(64, 48), new NativeHandle(NativeHandleKind::COCOA_LAYER, $host->pointer())))->toBeTrue()
            ->and($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->sync())->toBe(PresentSync::SYNCED)
            ->and($painter->setSync(PresentSync::IMMEDIATE))->toBeFalse()
            ->and($painter->prepareOn($surface))->toBeTrue()
            ->and($joined()->displaySyncEnabled())->toBeTrue()
            ->and($painter->setSync(PresentSync::IMMEDIATE))->toBeTrue()
            ->and($painter->sync())->toBe(PresentSync::IMMEDIATE)
            ->and($joined()->displaySyncEnabled())->toBeFalse()
            ->and($painter->setSync(PresentSync::LATEST))->toBeFalse()
            ->and($painter->sync())->toBe(PresentSync::IMMEDIATE)
            ->and($joined()->displaySyncEnabled())->toBeFalse()
            ->and($painter->setSync(PresentSync::SYNCED))->toBeTrue()
            ->and($joined()->displaySyncEnabled())->toBeTrue();

        // A window settles to its size after it opens, and the painter's target is made again on the
        // same layer: the painter still has its layer to set, and keeps the way it shows frames.
        expect($painter->setSync(PresentSync::IMMEDIATE))->toBeTrue()
            ->and($target->place(new SurfaceGeometry(128, 96), new NativeHandle(NativeHandleKind::COCOA_LAYER, $host->pointer())))->toBeTrue()
            ->and($painter->prepareOn($surface))->toBeTrue()
            ->and($painter->sync())->toBe(PresentSync::IMMEDIATE)
            ->and($joined()->displaySyncEnabled())->toBeFalse()
            ->and($painter->setSync(PresentSync::SYNCED))->toBeTrue()
            ->and($joined()->displaySyncEnabled())->toBeTrue()
            ->and($host->sublayers())->toHaveCount(1);
    } finally {
        $painter->release();
        $bridge->takeOffline();
    }

    expect($host->sublayers())->toBe([]);
});

it('reads data by element in both stages, from bytes and by address, and written over in place', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    expect($bridge->bringOnline())->toBeTrue();

    try {
        expect(DataCheck::pictures($bridge->painter('data')))->toBe(DataCheck::expected())
            ->and($log->warnings())->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('computes, reads what it computed back, and draws from it, in the order it is asked', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    expect($bridge->bringOnline())->toBeTrue();

    try {
        expect(ComputeCheck::answers($bridge->painter('compute')))->toBe(ComputeCheck::expected())
            ->and($log->warnings())->toBe([]);
    } finally {
        expect($bridge->takeOffline())->toBeTrue();
    }
});

it('draws and computes with a block of values longer than Metal takes inline', function () {
    $log = new SceneLog();
    $bridge = new MetalPaintingBridge(makeMetalApp($log));
    $bridge->bringOnline();
    $painter = $bridge->painter('long');
    $sources = dirname(__DIR__, 2).'/vendor/venusian/topside/src/Surface/Painting/Testing/Shaders';
    $painter->load(new ShaderSet(
        'long',
        new Shader('double', null, [new ShaderSource('glsl', ShaderStage::COMPUTE, file_get_contents("{$sources}/compute-double.comp"))]),
        new Shader('gray', null, [
            new ShaderSource('glsl', ShaderStage::VERTEX, file_get_contents("{$sources}/compute-gray.vert")),
            new ShaderSource('glsl', ShaderStage::FRAGMENT, file_get_contents("{$sources}/compute-gray.frag")),
        ]),
    ));
    $copy = posi_mem_alloc(64);
    $painter->prepare(new SurfaceGeometry(16, 1), PixelFormat::ARGB8888, new PixelMemory($copy, 64));
    $held = $painter->buffer(64, pack('V16', ...range(1, 16)));
    $table = $painter->data(str_repeat("\0", 16), DataFormat::UBYTE, 16, 1);

    expect($painter->compute('double', 4, values: str_pad(pack('V4', 3, 0, 0, 0), 5000, "\0"), buffers: [1 => $held], textures: [2 => $table]))->toBeTrue();

    memcpy($copy, $painter->reading($held)->wait()->address, 64);

    expect(array_values(unpack('V16', posi_mem_read($copy, 64))))->toBe(array_map(fn (int $n) => $n * 3, range(1, 16)));

    $painter->begin();
    $drawn = $painter->draw('gray', null, 4, values: str_pad(pack('g4', -1.0, 1.0, -1.0, 1.0), 5000, "\0"), textures: [1 => $held]);

    expect($painter->end() && $drawn)->toBeTrue()
        ->and(unpack('V', posi_mem_read($copy, 4))[1] & 0xFF)->toBe(3)
        ->and($log->warnings())->toBe([]);

    $bridge->takeOffline();
    posi_mem_free($copy);
});
