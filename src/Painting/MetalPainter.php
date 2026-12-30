<?php

namespace Jovian\Graphics\Metal\Painting;

use CALayer;
use MTLSize;
use MTLBuffer;
use MTLOrigin;
use MTLRegion;
use MTLTexture;
use MTLWinding;
use MTLCullMode;
use MTLIndexType;
use MTLViewport;
use CAMetalLayer;
use CAMetalDrawable;
use CATransaction;
use MTLClearColor;
use MTLLoadAction;
use MTLBlendFactor;
use MTLPixelFormat;
use MTLScissorRect;
use MTLStorageMode;
use MTLStoreAction;
use MTLTextureType;
use MTLSamplerState;
use MTLTextureUsage;
use MTLVertexFormat;
use MTLCommandBuffer;
use MTLPrimitiveType;
use MTLBlendOperation;
use MTLColorWriteMask;
use CAAutoresizingMask;
use MTLCompareFunction;
use MTLResourceOptions;
use MTLStencilOperation;
use MTLVertexDescriptor;
use MTLDepthStencilState;
use MTLSamplerDescriptor;
use MTLStencilDescriptor;
use MTLTextureDescriptor;
use MTLBlitCommandEncoder;
use MTLSamplerAddressMode;
use MTLVertexStepFunction;
use MTLCommandBufferStatus;
use MTLRenderPipelineState;
use MTLSamplerMinMagFilter;
use MTLRenderPassDescriptor;
use MTLRenderCommandEncoder;
use MTLDepthStencilDescriptor;
use MTLRenderPipelineDescriptor;
use Surface\Painting\Shading\ShaderDraw;
use Surface\Painting\Shading\ShaderCompute;
use Surface\Painting\Shading\ComputingPainter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Drawing\MemorySpan;
use Surface\Contracts\Painting\Shading\Winding;
use Surface\Contracts\Painting\Shading\PresentSync;
use Surface\Contracts\Painting\Shading\CullMode;
use Surface\Contracts\Painting\Shading\DataFormat;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\IndexFormat;
use Surface\Contracts\Painting\Shading\DepthCompare;
use Surface\Contracts\Painting\Shading\TargetShape;
use Surface\Contracts\Painting\Shading\TextureFormat;
use Surface\Contracts\Painting\Shading\BlendFactor;
use Surface\Contracts\Painting\Shading\StencilMode;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;

/**
 * Draws with the shaders it is handed through Metal. Every target is a 4-sample BGRA8 colour and
 * stencil pair that resolves into a 1-sample texture, so one pipeline serves every target. A shader's
 * binding b is Metal's index b, and the vertex data is at the last vertex buffer index, 30, so it
 * meets no block.
 *
 * When the application asks for depth, the stencil of every target is a 32-bit float depth and 8-bit
 * stencil texture, cleared to the far value wherever colour is cleared. A draw's depth compare, depth
 * write, cull mode and winding are read then; with none given a draw is as it always was.
 */
class MetalPainter extends ComputingPainter
{
    private int $vertex_index = 30;

    /** The most bytes Metal takes inline for one stage's argument; more goes in a buffer. */
    private int $inline_bytes = 4096;

    private ?MTLCommandBuffer $commands = null;

    private ?MTLRenderCommandEncoder $encoder = null;

    private ?MTLBlitCommandEncoder $blit = null;

    private MetalTarget|MetalShapedTarget|null $target = null;

    /** The drawable a whole frame on a layer is resolved into, taken as the frame's first pass opens. */
    private ?CAMetalDrawable $drawable = null;

    /** Whether the open pass resolves its samples into that drawable's picture. */
    private bool $onto_surface = false;

    /** @var array<string, MTLRenderPipelineState|false> by program, layout, factors, colour written, and the formats and samples of the target drawn into */
    private array $pipelines = [];

    /** @var array<string, ?MTLDepthStencilState> by stencil mode, depth compare and depth write */
    private array $stencils = [];

    /** Whether the application asked for depth: every target's stencil texture then holds depth too. */
    private readonly bool $depth;

    /** @var array<string, MTLSamplerState> by filter and spread */
    private array $samplers = [];

    /** @var array<string, array{0: MTLTexture, 1: MTLTexture}> cleared colour and stencil, by size */
    private array $blanks = [];

    /** @var array<int, MTLBuffer> the buffers behind memory made for a frame, by address */
    private array $memories = [];

    /** @var array<int, array{layer: CAMetalLayer, joined: bool, targets: int}> by the host layer's address */
    private array $layers = [];

    public function __construct(
        string $name,
        MetalPaintingBridge $bridge,
        private readonly MetalPaintingAPI $api,
        private readonly string $language,
    ) {
        parent::__construct($name, $bridge);

        $this->depth = $bridge->asksForDepth();
    }

    protected function language(): string
    {
        return $this->language;
    }

    /**
     * Metal's clip space has y up.
     */
    protected function clipSpaceYDown(): bool
    {
        return false;
    }

    /**
     * Metal's texture rows start at the top.
     */
    protected function rendersBottomUp(): bool
    {
        return false;
    }

    /**
     * drawMesh() reads a draw's depth compare, depth write, cull mode and winding.
     */
    protected function takesDrawState(): bool
    {
        return true;
    }

    /**
     * Metal's clip space has depth from 0 at the near plane to 1 at the far.
     */
    protected function clipSpaceDepthFromZero(): bool
    {
        return true;
    }

    protected function compileShader(ShaderSource $vertex, ShaderSource $fragment): mixed
    {
        $vertex_function = $this->compileStage($vertex);
        $fragment_function = is_null($vertex_function) ? null : $this->compileStage($fragment);

        return is_null($fragment_function) ? null : new MetalProgram($vertex_function, $fragment_function);
    }

    protected function compileCompute(ShaderSource $source): mixed
    {
        $function = $this->compileStage($source);
        $error = null;
        $state = is_null($function) ? null : $this->api->device()?->newComputePipelineStateWithFunctionError($function, $error);

        if (!is_null($function) && is_null($state)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not make a Metal compute pipeline: ".($error['localizedDescription'] ?? 'Metal answered none').'.');
        }

        return is_null($state) ? null : new MetalCompute($state, new MTLSize(...($source->group ?: [1, 1, 1])));
    }

    protected function freeShader(mixed $program): void
    {
        $prefix = spl_object_id($program).'|';

        foreach (array_keys($this->pipelines) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->pipelines[$key]);
            }
        }
    }

    protected function makeTarget(int $width, int $height, ?NativeHandle $handle, ?string $api): mixed
    {
        $results = null;

        if (!is_null($api) && ($api !== 'metal')) {
            $this->bridge->logFailure("Painter [{$this->name}] draws with Metal, not [{$api}].");
        } elseif (is_null($handle)) {
            $results = $this->makeOffscreen($width, $height);
        } else {
            $results = $this->targetOnHandle($width, $height, $handle);
        }

        return $results;
    }

    protected function freeFrameTarget(mixed $target): void
    {
        $this->finish();
        $this->drawable = null;

        if ($target instanceof MetalTarget && ($target->host !== 0) && isset($this->layers[$target->host])) {
            $kept = &$this->layers[$target->host];
            $kept['targets']--;

            if ($kept['targets'] <= 0) {
                if ($kept['joined']) {
                    CATransaction::begin();
                    CALayer::fromPointer($kept['layer']->pointer())->removeFromSuperlayer();
                    CATransaction::commit();
                }

                unset($this->layers[$target->host]);
            }
        }
    }

    protected function makeOffscreen(int $width, int $height): mixed
    {
        $colour = $this->texture(MTLPixelFormat::BGRA8_UNORM, $width, $height, 4, MTLStorageMode::PRIVATE, MTLTextureUsage::RENDER_TARGET->value);
        $stencil = $this->texture($this->stencilFormat(), $width, $height, 4, MTLStorageMode::PRIVATE, MTLTextureUsage::RENDER_TARGET->value);
        $resolved = $this->texture(
            MTLPixelFormat::BGRA8_UNORM,
            $width,
            $height,
            1,
            MTLStorageMode::MANAGED,
            MTLTextureUsage::RENDER_TARGET->value | MTLTextureUsage::SHADER_READ->value,
        );

        return (is_null($colour) || is_null($stencil) || is_null($resolved))
            ? null
            : new MetalTarget($width, $height, $colour, $stencil, $resolved);
    }

    protected function freeOffscreen(mixed $target): void
    {
        // Metal keeps a texture a command buffer still reads until the buffer completes.
    }

    /**
     * Metal has no call that reports these. Its limits are documented for each family of graphics
     * card, and every family macOS runs holds a texture of 16,384 pixels a side and writes 8 colours
     * in a pass. A shape Metal still cannot make is answered null by makeShapedTarget().
     */
    protected function targetLimits(): array
    {
        return ['side' => 16384, 'colors' => 8];
    }

    protected function makeShapedTarget(TargetShape $shape): mixed
    {
        $formats = array_map(fn (TextureFormat $format) => match ($format) {
            TextureFormat::BGRA_8 => MTLPixelFormat::BGRA8_UNORM,
            TextureFormat::RGBA_16_FLOAT => MTLPixelFormat::RGBA16_FLOAT,
            TextureFormat::R_8 => MTLPixelFormat::R8_UNORM,
        }, $shape->colors);
        $drawn = MTLTextureUsage::RENDER_TARGET->value;
        $read = $drawn | MTLTextureUsage::SHADER_READ->value;
        $colours = [];
        $resolved = [];

        foreach ($formats as $format) {
            if ($shape->samples === 1) {
                $colours[] = $resolved[] = $this->texture($format, $shape->width, $shape->height, 1, MTLStorageMode::PRIVATE, $read);
            } else {
                $colours[] = $this->texture($format, $shape->width, $shape->height, $shape->samples, MTLStorageMode::PRIVATE, $drawn);
                $resolved[] = $this->texture($format, $shape->width, $shape->height, 1, MTLStorageMode::PRIVATE, $read);
            }
        }

        // One texture holds the stencil every target carries and, with depth, the depth beside it.
        $stencil = $this->texture(
            $shape->depth ? MTLPixelFormat::DEPTH32_FLOAT_STENCIL8 : MTLPixelFormat::STENCIL8,
            $shape->width,
            $shape->height,
            $shape->samples,
            MTLStorageMode::PRIVATE,
            $shape->reads_depth ? $read : $drawn,
        );

        if (is_null($stencil) || in_array(null, $colours, true) || in_array(null, $resolved, true)) {
            return null;
        }

        return new MetalShapedTarget($shape->width, $shape->height, $shape->samples, $formats, $colours, $resolved, $stencil, $shape->depth);
    }

    protected function freeShapedTarget(mixed $target): void
    {
        // As an offscreen: Metal keeps a texture a command buffer still reads until the buffer completes.
    }

    protected function shapedTargetColor(mixed $target, int $index): mixed
    {
        return ($target instanceof MetalShapedTarget) ? ($target->read[$index] ?? null) : null;
    }

    /**
     * A draw that reads depth is handed the texture that holds it: a shader samples its depth.
     */
    protected function shapedTargetDepth(mixed $target): mixed
    {
        return ($target instanceof MetalShapedTarget) ? $target->stencil : null;
    }

    protected function makeTexture(Image $image): mixed
    {
        $results = null;

        if ($image->format() !== PixelFormat::ARGB8888) {
            $this->bridge->logFailure("Painter [{$this->name}] reads ARGB8888 images, not [{$image->format()->name}].");
        } else {
            $results = $this->texture(MTLPixelFormat::BGRA8_UNORM, $image->width(), $image->height(), 1, MTLStorageMode::MANAGED, MTLTextureUsage::SHADER_READ->value);
            $memory = $image->memory();
            $results?->replaceRegionMipmapLevelWithBytesBytesPerRow(
                new MTLRegion(new MTLOrigin(0, 0, 0), new MTLSize($image->width(), $image->height(), 1)),
                0,
                $memory->address,
                $memory->pitch,
            );
        }

        return $results;
    }

    protected function freeTexture(mixed $texture): void
    {
        // Metal keeps a texture a command buffer still reads until the buffer completes.
    }

    protected function makeMesh(string $data, VertexLayout $layout): mixed
    {
        return $this->api->device()?->newBufferWithBytesLengthOptions($data, strlen($data), MTLResourceOptions::STORAGE_MODE_SHARED);
    }

    protected function freeMesh(mixed $mesh): void
    {
        // Metal keeps a buffer a command buffer still reads until the buffer completes.
    }

    /**
     * Metal copies the bytes from the span's address into a buffer of its own.
     */
    protected function makeMeshFrom(MemorySpan $data, VertexLayout $layout): mixed
    {
        return $this->api->device()?->newBufferWithBytesLengthOptions($data->address, $data->length, MTLResourceOptions::STORAGE_MODE_SHARED);
    }

    protected function makeIndices(string|MemorySpan $data, IndexFormat $format): mixed
    {
        return $this->uploaded($data);
    }

    protected function freeIndices(mixed $indices): void
    {
        // Metal keeps a buffer a command buffer still reads until the buffer completes.
    }

    protected function writeMesh(mixed $mesh, string|MemorySpan $data, int $offset): bool
    {
        return $this->writeBuffer($mesh, $data, $offset);
    }

    protected function writeIndices(mixed $indices, string|MemorySpan $data, int $offset): bool
    {
        return $this->writeBuffer($indices, $data, $offset);
    }

    protected function dataSide(): int
    {
        return $this->targetLimits()['side'];
    }

    /**
     * Metal copies the rows from the string or from the span's address.
     */
    protected function makeData(string|MemorySpan $bytes, DataFormat $format, int $width, int $height): mixed
    {
        $results = $this->texture(self::dataFormat($format), $width, $height, 1, MTLStorageMode::MANAGED, MTLTextureUsage::SHADER_READ->value);
        $results?->replaceRegionMipmapLevelWithBytesBytesPerRow(
            new MTLRegion(new MTLOrigin(0, 0, 0), new MTLSize($width, $height, 1)),
            0,
            ($bytes instanceof MemorySpan) ? $bytes->address : $bytes,
            $width * $format->bytes(),
        );

        return $results;
    }

    /**
     * Copied on the graphics card from a buffer of the new rows, in order with the draws around it.
     */
    protected function writeData(mixed $native, string|MemorySpan $bytes, DataFormat $format, int $width, int $row, int $rows): bool
    {
        $from = ($native instanceof MTLTexture) ? $this->uploaded($bytes) : null;
        $blit = is_null($from) ? null : $this->blitEncoder();
        $stride = $width * $format->bytes();
        $blit?->copyFromBufferSourceOffsetSourceBytesPerRowSourceBytesPerImageSourceSizeToTextureDestinationSliceDestinationLevelDestinationOrigin(
            $from, 0, $stride, $stride * $rows, new MTLSize($width, $rows, 1), $native, 0, 0, new MTLOrigin(0, $row, 0),
        );

        return !is_null($blit);
    }

    protected function freeData(mixed $native): void
    {
        // Metal keeps a texture a command buffer still reads until the buffer completes.
    }

    /**
     * Metal reports no limit on how many groups run. A buffer too large for it is answered null as it
     * is made.
     */
    protected function computeLimits(): array
    {
        return ['bytes' => 0, 'groups' => [0, 0, 0]];
    }

    protected function makeComputeBuffer(int $bytes, string|MemorySpan|null $from): mixed
    {
        return is_null($from)
            ? $this->api->device()?->newBufferWithLengthOptions($bytes, MTLResourceOptions::STORAGE_MODE_SHARED)
            : $this->uploaded($from);
    }

    protected function freeComputeBuffer(mixed $native): void
    {
        // Metal keeps a buffer a command buffer still reads until the buffer completes.
    }

    protected function writeComputeBuffer(mixed $native, string|MemorySpan $from, int $first): bool
    {
        return $this->writeBuffer($native, $from, $first);
    }

    /**
     * Metal keeps the order of what each pass writes and reads, from one encoder to the next.
     */
    protected function runCompute(ShaderCompute $compute): bool
    {
        $this->closeBlit();
        $encoder = ($compute->program instanceof MetalCompute) ? $this->commands()?->computeCommandEncoder() : null;

        if (is_null($encoder)) {
            return false;
        }

        $encoder->setComputePipelineState($compute->program->state);
        $length = strlen($compute->values);

        if ($length > $this->inline_bytes) {
            $encoder->setBufferOffsetAtIndex($this->uploaded($compute->values), 0, 0);
        } elseif ($length > 0) {
            $encoder->setBytesLengthAtIndex($compute->values, $length, 0);
        }

        foreach ($compute->buffers as $binding => [$native]) {
            $encoder->setBufferOffsetAtIndex($native, 0, $binding);
        }

        foreach ($compute->textures as $binding => [$native, $filter, $spread]) {
            $encoder->setTextureAtIndex(($native instanceof MetalTarget) ? $native->resolved : $native, $binding);
            $encoder->setSamplerStateAtIndex($this->sampler($filter, $spread), $binding);
        }

        $encoder->dispatchThreadgroupsThreadsPerThreadgroup(new MTLSize(...$compute->groups), $compute->program->group);
        $encoder->endEncoding();

        return true;
    }

    /**
     * Copied on the graphics card into a buffer the CPU sees too, whose address Metal gives.
     */
    protected function startRead(mixed $native, int $bytes, mixed $lent): mixed
    {
        $into = ($lent instanceof MetalRead)
            ? $lent->into
            : $this->api->device()?->newBufferWithLengthOptions($bytes, MTLResourceOptions::STORAGE_MODE_SHARED);
        $blit = is_null($into) ? null : $this->blitEncoder();

        if (is_null($blit)) {
            return null;
        }

        $blit->copyFromBufferSourceOffsetToBufferDestinationOffsetSize($native, 0, $into, 0, $bytes);
        $this->closeBlit();
        $commands = $this->commands;
        $commands->commit();
        $this->commands = null;

        return new MetalRead($commands, $into, $bytes);
    }

    protected function endRead(mixed $read, bool $waits): MemorySpan|false|null
    {
        if ($waits) {
            $read->commands->waitUntilCompleted();
        }

        $status = $read->commands->status();

        if ($status === MTLCommandBufferStatus::ERROR) {
            $this->bridge->logFailure("Painter [{$this->name}] could not read a buffer back: ".($read->commands->error()['localizedDescription'] ?? 'no reason given').'.');

            return false;
        }

        return ($status === MTLCommandBufferStatus::COMPLETED) ? new MemorySpan($read->into->contents(), $read->bytes) : null;
    }

    protected function freeRead(mixed $read): void
    {
        // Metal keeps a buffer a command buffer still writes until the buffer completes.
    }

    protected function makeMemory(int $width, int $height): ?PixelMemory
    {
        $buffer = $this->api->device()?->newBufferWithLengthOptions($width * $height * 4, MTLResourceOptions::STORAGE_MODE_SHARED);
        $results = null;

        if (!is_null($buffer)) {
            $results = new PixelMemory($buffer->contents(), $width * 4);
            $this->memories[$results->address] = $buffer;
        }

        return $results;
    }

    protected function freeMemory(PixelMemory $memory): void
    {
        $this->finish();
        unset($this->memories[$memory->address]);
    }

    protected function beginPass(mixed $target, array $clear): bool
    {
        $whole = array_any($clear, fn (Rect $rect) => ($rect->x <= 0) && ($rect->y <= 0)
            && (($rect->x + $rect->width) >= $target->width) && (($rect->y + $rect->height) >= $target->height));

        // A target of a caller's shape is cleared whole as it is entered, or loaded: never in part.
        if (!$whole && !empty($clear) && ($target instanceof MetalTarget)) {
            $this->clearAreas($target, $clear);
        }

        $this->closeBlit();
        $descriptor = MTLRenderPassDescriptor::renderPassDescriptor();
        $shaped = $target instanceof MetalShapedTarget;
        $picture = $shaped ? null : $this->surfacePicture($target);

        foreach ($shaped ? $target->colours : [$target->colour] as $index => $texture) {
            $colour = $descriptor->colorAttachments()->objectAtIndexedSubscript($index);
            $colour->setTexture($texture);
            $colour->setLoadAction($whole ? MTLLoadAction::CLEAR : MTLLoadAction::LOAD);
            $colour->setClearColor(new MTLClearColor(0.0, 0.0, 0.0, 0.0));

            if ($shaped && ($target->samples === 1)) {
                $colour->setStoreAction(MTLStoreAction::STORE);
            } else {
                // The samples are kept either way; a whole frame on a layer resolves into what is shown.
                $colour->setResolveTexture($shaped ? $target->read[$index] : ($picture ?? $target->resolved));
                $colour->setStoreAction(MTLStoreAction::STORE_AND_MULTISAMPLE_RESOLVE);
            }
        }

        $this->onto_surface = !is_null($picture);

        $stencil = $descriptor->stencilAttachment();
        $stencil->setTexture($target->stencil);
        $stencil->setLoadAction($whole ? MTLLoadAction::CLEAR : MTLLoadAction::LOAD);
        $stencil->setClearStencil(0);
        $stencil->setStoreAction(MTLStoreAction::STORE);

        if ($shaped ? $target->depth : $this->depth) {
            $depth = $descriptor->depthAttachment();
            $depth->setTexture($target->stencil);
            $depth->setLoadAction($whole ? MTLLoadAction::CLEAR : MTLLoadAction::LOAD);
            $depth->setClearDepth(1.0);
            $depth->setStoreAction(MTLStoreAction::STORE);
        }

        $this->encoder = $this->commands()?->renderCommandEncoderWithDescriptor($descriptor);

        if (is_null($this->encoder)) {
            $this->onto_surface = false;
            $this->bridge->logFailure("Painter [{$this->name}] could not open a Metal render pass.");

            return false;
        }

        $this->target = $target;
        $this->encoder->setViewport(new MTLViewport(0.0, 0.0, (float) $target->width, (float) $target->height, 0.0, 1.0));
        $this->encoder->setCullMode(MTLCullMode::NONE);
        $this->encoder->setStencilReferenceValue(0);

        return true;
    }

    /**
     * A pass that resolved into the drawable and is ended before the frame is: the target's own
     * picture, which a capture or a copy reads, is brought up to it.
     */
    protected function endPass(): void
    {
        $this->encoder?->endEncoding();
        $this->encoder = null;

        if ($this->onto_surface && ($this->target instanceof MetalTarget) && !is_null($this->drawable)) {
            $this->blitEncoder()?->copyFromTextureSourceSliceSourceLevelSourceOriginSourceSizeToTextureDestinationSliceDestinationLevelDestinationOrigin(
                $this->drawable->texture(), 0, 0, new MTLOrigin(0, 0, 0), new MTLSize($this->target->width, $this->target->height, 1),
                $this->target->resolved, 0, 0, new MTLOrigin(0, 0, 0),
            );
        }

        $this->onto_surface = false;
        $this->target = null;
    }

    /**
     * A Metal layer shows a drawable at the display's next refresh, or at once: synced and immediate.
     * It has no way that keeps only the newest of the frames waiting, so latest is refused.
     */
    protected function applySync(PresentSync $sync): bool
    {
        // The layers the painter holds a target on: one, kept through each time its target is made again.
        if (empty($this->layers) || ($sync === PresentSync::LATEST)) {
            return false;
        }

        CATransaction::begin();

        foreach ($this->layers as $kept) {
            $kept['layer']->setDisplaySyncEnabled($sync === PresentSync::SYNCED);
        }

        CATransaction::commit();

        return true;
    }

    /**
     * The open pass was opened resolving into the drawable's picture: ending it puts the finished
     * frame there, and the drawable is presented. No finished picture is copied.
     */
    protected function finishOnSurface(mixed $target): bool
    {
        if (!$this->onto_surface || is_null($this->encoder) || is_null($this->drawable)) {
            return false;
        }

        $this->encoder->endEncoding();
        $this->encoder = null;
        $this->target = null;
        $this->onto_surface = false;
        $commands = $this->commands();
        $commands->presentDrawable($this->drawable);
        $commands->commit();
        $this->commands = null;
        $this->drawable = null;

        return true;
    }

    /**
     * The picture of the drawable a pass on this target resolves into, when the pass may be the one a
     * whole frame is finished from and the drawable is the target's size; null for any other pass.
     * The drawable is taken once for a frame and kept until the frame is shown.
     */
    private function surfacePicture(MetalTarget $target): ?MTLTexture
    {
        if (is_null($target->layer) || !$this->endsOnSurface()) {
            return null;
        }

        $this->drawable ??= $target->layer->nextDrawable();
        $picture = $this->drawable?->texture();

        return (!is_null($picture) && ($picture->width() === $target->width) && ($picture->height() === $target->height)) ? $picture : null;
    }

    protected function drawMesh(ShaderDraw $draw): void
    {
        $encoder = $this->encoder;
        $pipeline = is_null($encoder) ? null : $this->pipeline($draw);
        $scissor = is_null($pipeline) ? null : $this->scissorRect($draw->scissor);

        if (!is_null($scissor)) {
            $encoder->setRenderPipelineState($pipeline);
            $encoder->setDepthStencilState($this->stencilState($draw->stencil, $draw->depth, $draw->writes_depth));
            $this->face($encoder, $draw);
            $encoder->setScissorRect($scissor);
            $this->bindValues($encoder, $draw->values);
            $this->bindTextures($encoder, $draw->textures);

            foreach ($draw->buffers as $binding => $native) {
                $encoder->setVertexBufferOffsetAtIndex($native, 0, $binding);
                $encoder->setFragmentBufferOffsetAtIndex($native, 0, $binding);
            }

            $start = $this->bindVertices($encoder, $draw);

            if ($draw->indices instanceof MTLBuffer) {
                $encoder->drawIndexedPrimitivesIndexCountIndexTypeIndexBufferIndexBufferOffsetInstanceCount(
                    MTLPrimitiveType::TRIANGLE,
                    $draw->count,
                    $draw->index_format === IndexFormat::UINT_32 ? MTLIndexType::UINT32 : MTLIndexType::UINT16,
                    $draw->indices,
                    $draw->first * ($draw->index_format?->bytes() ?? 2),
                    $draw->instances,
                );
            } else {
                $encoder->drawPrimitivesVertexStartVertexCountInstanceCount(
                    $draw->strip ? MTLPrimitiveType::TRIANGLE_STRIP : MTLPrimitiveType::TRIANGLE,
                    $start,
                    $draw->count,
                    $draw->instances,
                );
            }
        }
    }

    protected function copyTarget(mixed $from, mixed $into, array $areas): void
    {
        $blit = $this->blitEncoder();

        foreach ($areas as $area) {
            $region = $this->region($area, min($from->width, $into->width), min($from->height, $into->height));

            if (!is_null($region)) {
                foreach ([[$from->colour, $into->colour], [$from->stencil, $into->stencil], [$from->resolved, $into->resolved]] as [$source, $destination]) {
                    $blit?->copyFromTextureSourceSliceSourceLevelSourceOriginSourceSizeToTextureDestinationSliceDestinationLevelDestinationOrigin(
                        $source, 0, 0, $region->origin, $region->size, $destination, 0, 0, $region->origin,
                    );
                }
            }
        }
    }

    protected function show(mixed $target): bool
    {
        // The drawable a whole frame took as it began is the one shown, when the frame was not finished onto it.
        $drawable = $this->drawable ?? $target->layer?->nextDrawable();
        $this->drawable = null;

        if (is_null($drawable)) {
            $this->bridge->logFailure("Painter [{$this->name}] was given no drawable by its Metal layer.");

            return false;
        }

        $texture = $drawable->texture();
        $size = new MTLSize(min($texture->width(), $target->width), min($texture->height(), $target->height), 1);
        $this->blitEncoder()?->copyFromTextureSourceSliceSourceLevelSourceOriginSourceSizeToTextureDestinationSliceDestinationLevelDestinationOrigin(
            $target->resolved, 0, 0, new MTLOrigin(0, 0, 0), $size, $texture, 0, 0, new MTLOrigin(0, 0, 0),
        );
        $this->closeBlit();
        $commands = $this->commands();
        $commands->presentDrawable($drawable);
        $commands->commit();
        $this->commands = null;

        return true;
    }

    protected function readInto(mixed $target, PixelMemory $memory, array $areas): bool
    {
        $this->blitEncoder()?->synchronizeResource($target->resolved);

        if (!$this->finish()) {
            return false;
        }

        foreach ($areas as $area) {
            $region = $this->region($area, $target->width, $target->height);

            if (!is_null($region)) {
                $target->resolved->getBytesBytesPerRowFromRegionMipmapLevel(
                    $memory->address + ($region->origin->y * $memory->pitch) + ($region->origin->x * 4),
                    $memory->pitch,
                    $region,
                    0,
                );
            }
        }

        return true;
    }

    private function compileStage(ShaderSource $source): mixed
    {
        $error = null;
        $library = $this->api->device()?->newLibraryWithSourceOptionsError($source->code, null, $error);
        $function = $library?->newFunctionWithName($source->entry);

        if (is_null($function)) {
            $reason = is_null($library) ? ($error['localizedDescription'] ?? 'Metal answered no library') : "it has no function [{$source->entry}]";
            $this->bridge->logFailure("Painter [{$this->name}] could not compile a {$source->stage->value} stage: {$reason}");
        }

        return $function;
    }

    /**
     * A target whose frames are shown on the layer the handle leads to.
     */
    private function targetOnHandle(int $width, int $height, NativeHandle $handle): ?MetalTarget
    {
        $results = null;
        $host = $this->hostLayer($handle);
        $kept = is_null($host) ? null : $this->metalLayer($host);
        $frame = is_null($kept) ? null : $this->makeOffscreen($width, $height);

        if (!is_null($frame)) {
            CATransaction::begin();
            $kept->setDevice($this->api->device());
            $kept->setPixelFormat(MTLPixelFormat::BGRA8_UNORM);
            $kept->setFramebufferOnly(false);
            $kept->setDrawableSize([(float) $width, (float) $height]);
            CATransaction::commit();
            $this->layers[$host->pointer()]['targets']++;
            $results = new MetalTarget($width, $height, $frame->colour, $frame->stencil, $frame->resolved, $kept, $host->pointer());
        }

        return $results;
    }

    /**
     * The layer a window, a view or a layer handle leads to; null, logged, for another kind, for a
     * view with no layer, and where AppKit refuses the call on this thread.
     */
    private function hostLayer(NativeHandle $handle): ?CALayer
    {
        [$results, $reason] = MetalHost::layer($handle);

        if (!is_null($reason)) {
            $this->bridge->logFailure("Painter [{$this->name}] found no layer to draw on: {$reason}.");
        }

        return $results;
    }

    /**
     * The host itself when it is a Metal layer; otherwise a Metal layer of the painter's own, joined to
     * the host at its bounds and resized with it. Either is kept while a target is made on it.
     */
    private function metalLayer(CALayer $host): CAMetalLayer
    {
        $address = $host->pointer();

        if (!isset($this->layers[$address])) {
            $joined = !$host->isKindOfClass('CAMetalLayer');
            $layer = $joined ? CAMetalLayer::layer() : CAMetalLayer::fromPointer($address);

            if ($joined) {
                $sublayer = CALayer::fromPointer($layer->pointer());
                CATransaction::begin();
                $sublayer->setFrame($host->bounds());
                $sublayer->setAutoresizingMask(CAAutoresizingMask::WIDTH_SIZABLE->value | CAAutoresizingMask::HEIGHT_SIZABLE->value);
                $host->addSublayer($sublayer);
                CATransaction::commit();
            }

            $this->layers[$address] = ['layer' => $layer, 'joined' => $joined, 'targets' => 0];
        }

        return $this->layers[$address]['layer'];
    }

    private function texture(MTLPixelFormat $format, int $width, int $height, int $samples, MTLStorageMode $storage, int $usage): ?MTLTexture
    {
        $descriptor = MTLTextureDescriptor::texture2DDescriptorWithPixelFormatWidthHeightMipmapped($format, $width, $height, false);
        $descriptor->setTextureType($samples > 1 ? MTLTextureType::TYPE_2D_MULTISAMPLE : MTLTextureType::TYPE_2D);
        $descriptor->setSampleCount($samples);
        $descriptor->setStorageMode($storage);
        $descriptor->setUsage($usage);

        return $this->api->device()?->newTextureWithDescriptor($descriptor);
    }

    /**
     * Copies the rectangles from a cleared colour and stencil pair of the target's size, since Metal
     * clears only whole attachments.
     *
     * @param list<Rect> $clear
     */
    private function clearAreas(MetalTarget $target, array $clear): void
    {
        [$colour, $stencil] = $this->blank($target->width, $target->height);
        $blit = $this->blitEncoder();

        foreach ($clear as $area) {
            $region = $this->region($area, $target->width, $target->height);

            if (!is_null($region)) {
                foreach ([[$colour, $target->colour], [$stencil, $target->stencil]] as [$source, $destination]) {
                    $blit?->copyFromTextureSourceSliceSourceLevelSourceOriginSourceSizeToTextureDestinationSliceDestinationLevelDestinationOrigin(
                        $source, 0, 0, $region->origin, $region->size, $destination, 0, 0, $region->origin,
                    );
                }
            }
        }
    }

    /**
     * @return array{0: MTLTexture, 1: MTLTexture} a colour and stencil pair cleared once, by a pass
     *         that draws nothing
     */
    private function blank(int $width, int $height): array
    {
        $key = "{$width}x{$height}";

        if (!isset($this->blanks[$key])) {
            $made = $this->makeOffscreen($width, $height);
            $this->closeBlit();
            $descriptor = MTLRenderPassDescriptor::renderPassDescriptor();
            $colour = $descriptor->colorAttachments()->objectAtIndexedSubscript(0);
            $colour->setTexture($made->colour);
            $colour->setLoadAction(MTLLoadAction::CLEAR);
            $colour->setClearColor(new MTLClearColor(0.0, 0.0, 0.0, 0.0));
            $colour->setStoreAction(MTLStoreAction::STORE);
            $stencil = $descriptor->stencilAttachment();
            $stencil->setTexture($made->stencil);
            $stencil->setLoadAction(MTLLoadAction::CLEAR);
            $stencil->setClearStencil(0);
            $stencil->setStoreAction(MTLStoreAction::STORE);

            if ($this->depth) {
                $depth = $descriptor->depthAttachment();
                $depth->setTexture($made->stencil);
                $depth->setLoadAction(MTLLoadAction::CLEAR);
                $depth->setClearDepth(1.0);
                $depth->setStoreAction(MTLStoreAction::STORE);
            }

            $this->commands()?->renderCommandEncoderWithDescriptor($descriptor)?->endEncoding();
            $this->blanks[$key] = [$made->colour, $made->stencil];
        }

        return $this->blanks[$key];
    }

    private function pipeline(ShaderDraw $draw): ?MTLRenderPipelineState
    {
        // A pipeline is made for the formats and samples of the target the open pass draws into.
        $shaped = ($this->target instanceof MetalShapedTarget) ? $this->target : null;
        $samples = $shaped?->samples ?? 4;
        $formats = $shaped?->formats ?? [MTLPixelFormat::BGRA8_UNORM];
        $has_depth = $shaped?->depth ?? $this->depth;
        $stencil_format = $has_depth ? MTLPixelFormat::DEPTH32_FLOAT_STENCIL8 : MTLPixelFormat::STENCIL8;
        $key = implode('|', [
            spl_object_id($draw->program),
            $this->layoutKey($draw->layout),
            $draw->color_source->value,
            $draw->color_target->value,
            $draw->alpha_source->value,
            $draw->alpha_target->value,
            $draw->writes_color ? 'writes' : 'masks',
            $samples,
            implode(',', array_map(fn (MTLPixelFormat $format) => $format->value, $formats)),
            $stencil_format->value,
            $has_depth ? 'depth' : 'flat',
        ]);

        if (!isset($this->pipelines[$key])) {
            $descriptor = MTLRenderPipelineDescriptor::new();
            $descriptor->setVertexFunction($draw->program->vertex);
            $descriptor->setFragmentFunction($draw->program->fragment);
            $descriptor->setVertexDescriptor($this->vertexDescriptor($draw->layout));
            $descriptor->setRasterSampleCount($samples);
            $descriptor->setStencilAttachmentPixelFormat($stencil_format);

            if ($has_depth) {
                $descriptor->setDepthAttachmentPixelFormat($stencil_format);
            }

            // A draw's blend applies to every colour it writes.
            foreach ($formats as $index => $format) {
                $colour = $descriptor->colorAttachments()->objectAtIndexedSubscript($index);
                $colour->setPixelFormat($format);
                $colour->setBlendingEnabled(true);
                $colour->setRgbBlendOperation(MTLBlendOperation::ADD);
                $colour->setAlphaBlendOperation(MTLBlendOperation::ADD);
                $colour->setSourceRGBBlendFactor(self::factor($draw->color_source));
                $colour->setDestinationRGBBlendFactor(self::factor($draw->color_target));
                $colour->setSourceAlphaBlendFactor(self::factor($draw->alpha_source));
                $colour->setDestinationAlphaBlendFactor(self::factor($draw->alpha_target));
                $colour->setWriteMask($draw->writes_color ? MTLColorWriteMask::ALL : MTLColorWriteMask::NONE);
            }

            $error = null;
            $state = $this->api->device()?->newRenderPipelineStateWithDescriptorError($descriptor, $error);

            if (is_null($state)) {
                $this->bridge->logFailure(
                    "Painter [{$this->name}] could not make a Metal pipeline: ".($error['localizedDescription'] ?? 'Metal answered none').'.',
                );
            }

            $this->pipelines[$key] = $state ?? false;
        }

        return $this->pipelines[$key] ?: null;
    }

    private function layoutKey(?VertexLayout $layout): string
    {
        $results = 'none';

        if (!is_null($layout)) {
            $results = "{$layout->stride}:{$layout->step->value}";

            foreach ($layout->attributes as $attribute) {
                $results .= ":{$attribute->location}={$attribute->format->value}@{$attribute->offset}";
            }
        }

        return $results;
    }

    private function vertexDescriptor(?VertexLayout $layout): ?MTLVertexDescriptor
    {
        $results = null;

        if (!is_null($layout)) {
            $results = MTLVertexDescriptor::vertexDescriptor();

            foreach ($layout->attributes as $attribute) {
                $described = $results->attributes()->objectAtIndexedSubscript($attribute->location);
                $described->setFormat(self::format($attribute->format));
                $described->setOffset($attribute->offset);
                $described->setBufferIndex($this->vertex_index);
            }

            $buffer = $results->layouts()->objectAtIndexedSubscript($this->vertex_index);
            $buffer->setStride($layout->stride);
            $buffer->setStepFunction($layout->step === VertexStep::INSTANCE ? MTLVertexStepFunction::PER_INSTANCE : MTLVertexStepFunction::PER_VERTEX);
        }

        return $results;
    }

    private function stencilState(StencilMode $mode, DepthCompare $depth, bool $writes_depth): ?MTLDepthStencilState
    {
        $key = "{$mode->value}|{$depth->value}|".($writes_depth ? 'writes' : 'keeps');

        if (!array_key_exists($key, $this->stencils)) {
            $descriptor = MTLDepthStencilDescriptor::new();
            $descriptor->setDepthCompareFunction(match ($depth) {
                DepthCompare::ALWAYS => MTLCompareFunction::ALWAYS,
                DepthCompare::NEVER => MTLCompareFunction::NEVER,
                DepthCompare::LESS => MTLCompareFunction::LESS,
                DepthCompare::LESS_OR_EQUAL => MTLCompareFunction::LESS_EQUAL,
                DepthCompare::EQUAL => MTLCompareFunction::EQUAL,
                DepthCompare::NOT_EQUAL => MTLCompareFunction::NOT_EQUAL,
                DepthCompare::GREATER_OR_EQUAL => MTLCompareFunction::GREATER_EQUAL,
                DepthCompare::GREATER => MTLCompareFunction::GREATER,
            });
            $descriptor->setDepthWriteEnabled($writes_depth);
            $faces = match ($mode) {
                StencilMode::NONE => null,
                StencilMode::NON_ZERO => [
                    self::stencil(MTLCompareFunction::ALWAYS, MTLStencilOperation::INCREMENT_WRAP),
                    self::stencil(MTLCompareFunction::ALWAYS, MTLStencilOperation::DECREMENT_WRAP),
                ],
                StencilMode::EVEN_ODD => [
                    self::stencil(MTLCompareFunction::ALWAYS, MTLStencilOperation::INVERT),
                    self::stencil(MTLCompareFunction::ALWAYS, MTLStencilOperation::INVERT),
                ],
                StencilMode::COVER => [
                    self::stencil(MTLCompareFunction::NOT_EQUAL, MTLStencilOperation::ZERO),
                    self::stencil(MTLCompareFunction::NOT_EQUAL, MTLStencilOperation::ZERO),
                ],
            };

            if (!is_null($faces)) {
                $descriptor->setFrontFaceStencil($faces[0]);
                $descriptor->setBackFaceStencil($faces[1]);
            }

            $this->stencils[$key] = $this->api->device()?->newDepthStencilStateWithDescriptor($descriptor);
        }

        return $this->stencils[$key];
    }

    /**
     * Which triangles a draw leaves out. Metal's clip space has y up, as the picture is shown, so a
     * draw's winding is Metal's own. A draw that culls nothing is given the winding every draw had
     * before a draw could say: Metal's default, clockwise, which the stencil's two faces go by.
     */
    private function face(MTLRenderCommandEncoder $encoder, ShaderDraw $draw): void
    {
        $encoder->setCullMode(match ($draw->cull) {
            CullMode::NONE => MTLCullMode::NONE,
            CullMode::BACK => MTLCullMode::BACK,
            CullMode::FRONT => MTLCullMode::FRONT,
        });
        $encoder->setFrontFacingWinding((($draw->cull === CullMode::NONE) || ($draw->front === Winding::CLOCKWISE))
            ? MTLWinding::CLOCKWISE
            : MTLWinding::COUNTER_CLOCKWISE);
    }

    /**
     * The stencil's format: with depth asked for, one texture holds both.
     */
    private function stencilFormat(): MTLPixelFormat
    {
        return $this->depth ? MTLPixelFormat::DEPTH32_FLOAT_STENCIL8 : MTLPixelFormat::STENCIL8;
    }

    /**
     * A buffer of the bytes, copied by Metal from the string or from the span's address.
     */
    private function uploaded(string|MemorySpan $data): ?MTLBuffer
    {
        return ($data instanceof MemorySpan)
            ? $this->api->device()?->newBufferWithBytesLengthOptions($data->address, $data->length, MTLResourceOptions::STORAGE_MODE_SHARED)
            : $this->api->device()?->newBufferWithBytesLengthOptions($data, strlen($data), MTLResourceOptions::STORAGE_MODE_SHARED);
    }

    /**
     * Writes over a buffer from $offset on, by a copy on the graphics card from a buffer of the new
     * bytes, in order with the draws before and after it.
     */
    private function writeBuffer(mixed $into, string|MemorySpan $data, int $offset): bool
    {
        $from = ($into instanceof MTLBuffer) ? $this->uploaded($data) : null;
        $blit = is_null($from) ? null : $this->blitEncoder();

        if (is_null($blit)) {
            return false;
        }

        $blit->copyFromBufferSourceOffsetToBufferDestinationOffsetSize(
            $from,
            0,
            $into,
            $offset,
            ($data instanceof MemorySpan) ? $data->length : strlen($data),
        );

        return true;
    }

    private static function stencil(MTLCompareFunction $compare, MTLStencilOperation $pass): MTLStencilDescriptor
    {
        $results = MTLStencilDescriptor::new();
        $results->setStencilCompareFunction($compare);
        $results->setStencilFailureOperation(MTLStencilOperation::KEEP);
        $results->setDepthFailureOperation(MTLStencilOperation::KEEP);
        $results->setDepthStencilPassOperation($pass);
        $results->setReadMask(0xFF);
        $results->setWriteMask(0xFF);

        return $results;
    }

    /**
     * The block's bytes at index 0 of both stages: inline up to Metal's limit, in a buffer above it.
     */
    private function bindValues(MTLRenderCommandEncoder $encoder, string $values): void
    {
        $length = strlen($values);

        if ($length > $this->inline_bytes) {
            $buffer = $this->api->device()?->newBufferWithBytesLengthOptions($values, $length, MTLResourceOptions::STORAGE_MODE_SHARED);
            $encoder->setVertexBufferOffsetAtIndex($buffer, 0, 0);
            $encoder->setFragmentBufferOffsetAtIndex($buffer, 0, 0);
        } elseif ($length > 0) {
            $encoder->setVertexBytesLengthAtIndex($values, $length, 0);
            $encoder->setFragmentBytesLengthAtIndex($values, $length, 0);
        }
    }

    /**
     * Each texture and its sampler at the binding's index of both stages.
     *
     * @param array<int, array{0: mixed, 1: ImageFilter, 2: Spread}> $textures
     */
    private function bindTextures(MTLRenderCommandEncoder $encoder, array $textures): void
    {
        foreach ($textures as $binding => [$native, $filter, $spread]) {
            $texture = ($native instanceof MetalTarget) ? $native->resolved : $native;
            $sampler = $this->sampler($filter, $spread);
            $encoder->setVertexTextureAtIndex($texture, $binding);
            $encoder->setVertexSamplerStateAtIndex($sampler, $binding);
            $encoder->setFragmentTextureAtIndex($texture, $binding);
            $encoder->setFragmentSamplerStateAtIndex($sampler, $binding);
        }
    }

    /**
     * Sets the draw's vertex data at the vertex index, and answers the vertex it starts at.
     */
    private function bindVertices(MTLRenderCommandEncoder $encoder, ShaderDraw $draw): int
    {
        $results = 0;

        if ($draw->mesh instanceof MTLBuffer) {
            $instanced = $draw->layout?->step === VertexStep::INSTANCE;
            $encoder->setVertexBufferOffsetAtIndex($draw->mesh, $instanced ? $draw->first * $draw->layout->stride : 0, $this->vertex_index);
            $results = $instanced ? 0 : $draw->first;
        } elseif (strlen($draw->vertices) > $this->inline_bytes) {
            $buffer = $this->api->device()?->newBufferWithBytesLengthOptions($draw->vertices, strlen($draw->vertices), MTLResourceOptions::STORAGE_MODE_SHARED);
            $encoder->setVertexBufferOffsetAtIndex($buffer, 0, $this->vertex_index);
            $results = $draw->first;
        } elseif ($draw->vertices !== '') {
            $encoder->setVertexBytesLengthAtIndex($draw->vertices, strlen($draw->vertices), $this->vertex_index);
            $results = $draw->first;
        }

        return $results;
    }

    private function sampler(ImageFilter $filter, Spread $spread): MTLSamplerState
    {
        $key = "{$filter->name}:{$spread->name}";

        if (!isset($this->samplers[$key])) {
            $descriptor = MTLSamplerDescriptor::new();
            $sampled = $filter === ImageFilter::NEAREST ? MTLSamplerMinMagFilter::NEAREST : MTLSamplerMinMagFilter::LINEAR;
            $address = match ($spread) {
                Spread::PAD => MTLSamplerAddressMode::CLAMP_TO_EDGE,
                Spread::REPEAT => MTLSamplerAddressMode::REPEAT,
                Spread::REFLECT => MTLSamplerAddressMode::MIRROR_REPEAT,
            };
            $descriptor->setMinFilter($sampled);
            $descriptor->setMagFilter($sampled);
            $descriptor->setSAddressMode($address);
            $descriptor->setTAddressMode($address);
            $this->samplers[$key] = $this->api->device()->newSamplerStateWithDescriptor($descriptor);
        }

        return $this->samplers[$key];
    }

    /**
     * The scissor in whole pixels inside the pass's target, the whole target when none; null when
     * nothing of it is inside.
     */
    private function scissorRect(?Rect $scissor): ?MTLScissorRect
    {
        $width = $this->target->width;
        $height = $this->target->height;
        $results = new MTLScissorRect(0, 0, $width, $height);

        if (!is_null($scissor)) {
            $region = $this->region($scissor, $width, $height);
            $results = is_null($region)
                ? null
                : new MTLScissorRect($region->origin->x, $region->origin->y, $region->size->width, $region->size->height);
        }

        return $results;
    }

    /**
     * An area in whole pixels, cut to a target of this size; null when nothing of it is inside.
     */
    private function region(Rect $area, int $width, int $height): ?MTLRegion
    {
        $left = max(0, (int) floor($area->x));
        $top = max(0, (int) floor($area->y));
        $right = min($width, (int) ceil($area->x + $area->width));
        $bottom = min($height, (int) ceil($area->y + $area->height));

        return (($right > $left) && ($bottom > $top))
            ? new MTLRegion(new MTLOrigin($left, $top, 0), new MTLSize($right - $left, $bottom - $top, 1))
            : null;
    }

    private function commands(): ?MTLCommandBuffer
    {
        return $this->commands ??= $this->api->queue()?->commandBuffer();
    }

    private function blitEncoder(): ?MTLBlitCommandEncoder
    {
        return $this->blit ??= $this->commands()?->blitCommandEncoder();
    }

    private function closeBlit(): void
    {
        $this->blit?->endEncoding();
        $this->blit = null;
    }

    /**
     * Ends what is encoded, commits it and waits for the GPU to finish it; false, logged, when Metal
     * reports an error.
     */
    private function finish(): bool
    {
        $results = true;
        $this->encoder?->endEncoding();
        $this->encoder = null;
        $this->closeBlit();

        if (!is_null($this->commands)) {
            $this->commands->commit();
            $this->commands->waitUntilCompleted();

            if ($this->commands->status() === MTLCommandBufferStatus::ERROR) {
                $results = false;
                $this->bridge->logFailure(
                    "Painter [{$this->name}] had a Metal command buffer fail: ".($this->commands->error()['localizedDescription'] ?? 'no reason given').'.',
                );
            }

            $this->commands = null;
        }

        return $results;
    }

    private static function factor(BlendFactor $factor): MTLBlendFactor
    {
        return match ($factor) {
            BlendFactor::ZERO => MTLBlendFactor::ZERO,
            BlendFactor::ONE => MTLBlendFactor::ONE,
            BlendFactor::SRC_ALPHA => MTLBlendFactor::SOURCE_ALPHA,
            BlendFactor::ONE_MINUS_SRC_ALPHA => MTLBlendFactor::ONE_MINUS_SOURCE_ALPHA,
            BlendFactor::ONE_MINUS_SRC_COLOR => MTLBlendFactor::ONE_MINUS_SOURCE_COLOR,
        };
    }

    private static function dataFormat(DataFormat $format): MTLPixelFormat
    {
        return match ($format) {
            DataFormat::UBYTE => MTLPixelFormat::R8_UINT,
            DataFormat::UBYTE_4 => MTLPixelFormat::RGBA8_UINT,
            DataFormat::SHORT => MTLPixelFormat::R16_SINT,
        };
    }

    private static function format(VertexFormat $format): MTLVertexFormat
    {
        return match ($format) {
            VertexFormat::FLOAT => MTLVertexFormat::FLOAT,
            VertexFormat::FLOAT_2 => MTLVertexFormat::FLOAT2,
            VertexFormat::FLOAT_3 => MTLVertexFormat::FLOAT3,
            VertexFormat::FLOAT_4 => MTLVertexFormat::FLOAT4,
            VertexFormat::UBYTE_4_NORMALIZED => MTLVertexFormat::UCHAR4_NORMALIZED,
            VertexFormat::UINT => MTLVertexFormat::UINT,
        };
    }
}
