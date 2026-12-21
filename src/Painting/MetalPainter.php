<?php

namespace Jovian\Graphics\Metal\Painting;

use NSView;
use CALayer;
use MTLSize;
use NSWindow;
use MTLBuffer;
use MTLOrigin;
use MTLRegion;
use TypeError;
use ValueError;
use MTLTexture;
use MTLCullMode;
use MTLViewport;
use CAMetalLayer;
use CATransaction;
use MTLClearColor;
use MTLLoadAction;
use MTLBlendFactor;
use MTLPixelFormat;
use MTLScissorRect;
use MTLStorageMode;
use MTLStoreAction;
use MTLTextureType;
use AppKitException;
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
use Surface\Painting\Shading\ShaderPainter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Painting\Shading\VertexStep;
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
 */
class MetalPainter extends ShaderPainter
{
    private int $vertex_index = 30;

    /** The most bytes Metal takes inline for one stage's argument; more goes in a buffer. */
    private int $inline_bytes = 4096;

    private ?MTLCommandBuffer $commands = null;

    private ?MTLRenderCommandEncoder $encoder = null;

    private ?MTLBlitCommandEncoder $blit = null;

    private ?MetalTarget $target = null;

    /** @var array<string, MTLRenderPipelineState|false> by program, layout, factors and colour written */
    private array $pipelines = [];

    /** @var array<string, ?MTLDepthStencilState> by stencil mode */
    private array $stencils = [];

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

    protected function compileShader(ShaderSource $vertex, ShaderSource $fragment): mixed
    {
        $vertex_function = $this->compileStage($vertex);
        $fragment_function = is_null($vertex_function) ? null : $this->compileStage($fragment);

        return is_null($fragment_function) ? null : new MetalProgram($vertex_function, $fragment_function);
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
        $stencil = $this->texture(MTLPixelFormat::STENCIL8, $width, $height, 4, MTLStorageMode::PRIVATE, MTLTextureUsage::RENDER_TARGET->value);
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

        if (!$whole && !empty($clear)) {
            $this->clearAreas($target, $clear);
        }

        $this->closeBlit();
        $descriptor = MTLRenderPassDescriptor::renderPassDescriptor();
        $colour = $descriptor->colorAttachments()->objectAtIndexedSubscript(0);
        $colour->setTexture($target->colour);
        $colour->setResolveTexture($target->resolved);
        $colour->setLoadAction($whole ? MTLLoadAction::CLEAR : MTLLoadAction::LOAD);
        $colour->setClearColor(new MTLClearColor(0.0, 0.0, 0.0, 0.0));
        $colour->setStoreAction(MTLStoreAction::STORE_AND_MULTISAMPLE_RESOLVE);
        $stencil = $descriptor->stencilAttachment();
        $stencil->setTexture($target->stencil);
        $stencil->setLoadAction($whole ? MTLLoadAction::CLEAR : MTLLoadAction::LOAD);
        $stencil->setClearStencil(0);
        $stencil->setStoreAction(MTLStoreAction::STORE);
        $this->encoder = $this->commands()?->renderCommandEncoderWithDescriptor($descriptor);

        if (is_null($this->encoder)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not open a Metal render pass.");

            return false;
        }

        $this->target = $target;
        $this->encoder->setViewport(new MTLViewport(0.0, 0.0, (float) $target->width, (float) $target->height, 0.0, 1.0));
        $this->encoder->setCullMode(MTLCullMode::NONE);
        $this->encoder->setStencilReferenceValue(0);

        return true;
    }

    protected function endPass(): void
    {
        $this->encoder?->endEncoding();
        $this->encoder = null;
        $this->target = null;
    }

    protected function drawMesh(ShaderDraw $draw): void
    {
        $encoder = $this->encoder;
        $pipeline = is_null($encoder) ? null : $this->pipeline($draw);
        $scissor = is_null($pipeline) ? null : $this->scissorRect($draw->scissor);

        if (!is_null($scissor)) {
            $encoder->setRenderPipelineState($pipeline);
            $encoder->setDepthStencilState($this->stencilState($draw->stencil));
            $encoder->setScissorRect($scissor);
            $this->bindValues($encoder, $draw->values);
            $this->bindTextures($encoder, $draw->textures);
            $start = $this->bindVertices($encoder, $draw);
            $encoder->drawPrimitivesVertexStartVertexCountInstanceCount(
                $draw->strip ? MTLPrimitiveType::TRIANGLE_STRIP : MTLPrimitiveType::TRIANGLE,
                $start,
                $draw->count,
                $draw->instances,
            );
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
        $drawable = $target->layer?->nextDrawable();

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
        $results = null;
        $reason = null;

        try {
            $results = match ($handle->kind) {
                NativeHandleKind::COCOA_LAYER => CALayer::fromPointer($handle->address),
                NativeHandleKind::COCOA_VIEW => NSView::fromPointer($handle->address)->layer(),
                NativeHandleKind::COCOA_WINDOW => NSWindow::fromPointer($handle->address)->contentView()?->layer(),
                default => null,
            };
            $reason = match (true) {
                !in_array($handle->kind, [NativeHandleKind::COCOA_LAYER, NativeHandleKind::COCOA_VIEW, NativeHandleKind::COCOA_WINDOW], true) => "Metal draws on a Cocoa layer, view or window, not a {$handle->kind->name} handle",
                is_null($results) => "the {$handle->kind->name} handle's view has no layer",
                default => null,
            };
        } catch (AppKitException|TypeError|ValueError $exception) {
            $results = null;
            $reason = $exception->getMessage();
        }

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
            $this->commands()?->renderCommandEncoderWithDescriptor($descriptor)?->endEncoding();
            $this->blanks[$key] = [$made->colour, $made->stencil];
        }

        return $this->blanks[$key];
    }

    private function pipeline(ShaderDraw $draw): ?MTLRenderPipelineState
    {
        $key = implode('|', [
            spl_object_id($draw->program),
            $this->layoutKey($draw->layout),
            $draw->color_source->value,
            $draw->color_target->value,
            $draw->alpha_source->value,
            $draw->alpha_target->value,
            $draw->writes_color ? 'writes' : 'masks',
        ]);

        if (!isset($this->pipelines[$key])) {
            $descriptor = MTLRenderPipelineDescriptor::new();
            $descriptor->setVertexFunction($draw->program->vertex);
            $descriptor->setFragmentFunction($draw->program->fragment);
            $descriptor->setVertexDescriptor($this->vertexDescriptor($draw->layout));
            $descriptor->setRasterSampleCount(4);
            $descriptor->setStencilAttachmentPixelFormat(MTLPixelFormat::STENCIL8);
            $colour = $descriptor->colorAttachments()->objectAtIndexedSubscript(0);
            $colour->setPixelFormat(MTLPixelFormat::BGRA8_UNORM);
            $colour->setBlendingEnabled(true);
            $colour->setRgbBlendOperation(MTLBlendOperation::ADD);
            $colour->setAlphaBlendOperation(MTLBlendOperation::ADD);
            $colour->setSourceRGBBlendFactor(self::factor($draw->color_source));
            $colour->setDestinationRGBBlendFactor(self::factor($draw->color_target));
            $colour->setSourceAlphaBlendFactor(self::factor($draw->alpha_source));
            $colour->setDestinationAlphaBlendFactor(self::factor($draw->alpha_target));
            $colour->setWriteMask($draw->writes_color ? MTLColorWriteMask::ALL : MTLColorWriteMask::NONE);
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

    private function stencilState(StencilMode $mode): ?MTLDepthStencilState
    {
        if (!array_key_exists($mode->value, $this->stencils)) {
            $descriptor = MTLDepthStencilDescriptor::new();
            $descriptor->setDepthCompareFunction(MTLCompareFunction::ALWAYS);
            $descriptor->setDepthWriteEnabled(false);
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

            $this->stencils[$mode->value] = $this->api->device()?->newDepthStencilStateWithDescriptor($descriptor);
        }

        return $this->stencils[$mode->value];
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
     * @param array<int, array{0: mixed, 1: ImageFilter, 2: Spread}> $textures
     */
    private function bindTextures(MTLRenderCommandEncoder $encoder, array $textures): void
    {
        foreach ($textures as $binding => [$native, $filter, $spread]) {
            $encoder->setFragmentTextureAtIndex(($native instanceof MetalTarget) ? $native->resolved : $native, $binding);
            $encoder->setFragmentSamplerStateAtIndex($this->sampler($filter, $spread), $binding);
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
