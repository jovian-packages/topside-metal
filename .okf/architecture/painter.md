---
type: Module
title: Painter
description: MetalPainter, Painting's metal library painter, its bridge, API and provider.
resource: src/Painting/MetalPainter.php
tags: [metal, painting, shaders, msl]
status: draft
generated: { by: claude-fable/5.2, at: 2026-12-17T12:00:00-05:00 }
sources:
  - id: painter
    resource: src/Painting/MetalPainter.php
    title: MetalPainter
  - id: bridge
    resource: src/Painting/MetalPaintingBridge.php
    title: MetalPaintingBridge
  - id: api
    resource: src/Painting/MetalPaintingAPI.php
    title: MetalPaintingAPI
  - id: provider
    resource: src/Providers/MetalServiceProvider.php
    title: MetalServiceProvider
  - id: config
    resource: config/metal.php
    title: config/metal.php
---
# Role
* Topside's `ShaderPainter` turns the fifteen drawing commands, and a caller's meshes, into passes and draws. `MetalPainter` fills its hooks with Metal calls; it holds no shader and decides nothing about a fill.[^painter]
* The provider merges `config/metal.php` under `painting.libraries.metal` and adds `metal` to Painting's libraries. The painter reads shaders in the language `language` names, `msl`.[^provider][^config]
* `MetalPaintingAPI` holds the one `MTLDevice` and its command queue, opened when the bridge comes online and let go when it goes offline. It is available when ext-metal and ext-appkit are both loaded.[^api]

# Targets
* A frame target is a BGRA8 colour texture and a STENCIL8 texture, four samples each, and a resolved BGRA8 texture. Offscreen targets and captures are made the same way.[^painter]
* Prepared into memory, the resolved texture is blitted into a shared `MTLBuffer` and its rows copied to the memory, for the areas repainted.
* Prepared on a surface, the handle is a `CALayer`'s address. A `CAMetalLayer` is the target's when the handle is one; otherwise the painter makes one, sizes it to the host's bounds, sets its autoresizing mask and adds it as a sublayer, all inside a `CATransaction`. Two targets on one host share the layer; the last release takes it out.
* `show()` takes the layer's next drawable, blits the resolved texture into it and commits with `presentDrawable`. Nothing waits on the display.

# Draws
* A program is a vertex and a fragment `MTLFunction`, each from a library Metal compiled from the stage's MSL with the entry the source names. A pipeline is kept for each program, layout, blend and colour-write combination.
* A block, image or sampler at binding `b` is `buffer(b)`, `texture(b)` and `sampler(b)`. The draw's vertex or instance data is at buffer 30. The values block is set for both stages.
* Stencil modes are depth-stencil states, kept by mode, depth compare and depth write. A scissor is set in whole pixels; clearing a rectangle is a pass that loads, then draws a cleared copy over it.
* Clip space has y up and rows start at the top, which the two orientation hooks answer. Depth runs from 0 at the near plane to 1 at the far.
* **Depth.** When the application asks for depth (`config.painting.depth`), every target's stencil texture is `DEPTH32_FLOAT_STENCIL8`, set as the pass's depth and stencil attachment and as both formats of every pipeline, and cleared to 1 wherever colour is cleared. With depth not asked for it is `STENCIL8`, as it was. A painter reads the setting once, as it is made.
* **A draw's state.** `takesDrawState()` is true. A draw's depth compare and depth write pick the depth-stencil state; its cull mode and winding are set on the encoder for each draw. Metal's clip space has y up, as the picture is shown, so a draw's winding is Metal's own. A draw that culls nothing is given clockwise, Metal's default, which is what every draw had before a draw could say and what the stencil's two faces go by.
* **A target of a caller's shape** is a `MetalShapedTarget`: a texture for each colour in the format asked (`BGRA8_UNORM`, `RGBA16_FLOAT`, `R8_UNORM`), a second set they resolve into when it has four samples, and one texture for its stencil, `DEPTH32_FLOAT_STENCIL8` when the shape has depth and `STENCIL8` when not. A pass on it attaches every colour, clears them all when it is entered and loads them when it is kept. A pipeline is made for the formats and samples of the target the open pass draws into, with the draw's blend on every colour. Depth that is read is the depth-stencil texture itself, made readable. Metal has no call that reports its limits, so the painter answers what every family macOS runs holds: 16,384 pixels a side and 8 colours.
* **Readied on the window's side.** `MetalPaintingBridge::readySurface()` runs on the thread that owns the window: it makes the Metal layer, joins it to the layer the handle leads to at that layer's bounds, resized with it, sets its scale from the window's, and answers a handle to the Metal layer. A host that is itself a Metal layer is used as it is. The painter, where it runs, finds a host that is already a Metal layer and neither makes nor joins one. `leaveSurface()` takes the layer out once the painter has let its target go. A painter used with no router still makes and joins its own layer, as it always did.
* **A whole frame is resolved into the drawable.** Metal is told where a pass resolves as the pass is opened, so `beginPass()` asks the base's `endsOnSurface()`: for a pass that may be the one a whole frame is finished from, on a layer, it takes the frame's drawable and names the drawable's picture as the resolve target, keeping the samples. `finishOnSurface()` ends that pass and presents the drawable; no finished picture is copied. A pass opened so and ended before the frame is, for a capture or a copy, has the drawable's picture copied into the target's own, which those read. A frame of changed rectangles, or one whose drawable is not the target's size, ends through `show()` as before, on the drawable the frame already took.

* **Indices.** Index data is an `MTLBuffer`, drawn with `drawIndexedPrimitives…InstanceCount` as a list of triangles from the first index's byte offset.
* **From memory, and written over.** A mesh or index set made from a `MemorySpan` is `newBufferWithBytes` from the span's address: Metal copies it. `update()` makes a buffer of the new bytes and copies it over the old with a blit, in order with the draws around it.

# Threads
* The bridge answers `leavesMainThread()` true and `leavesProcess()` false: a device and its drawables are used from any thread, and a layer's address means nothing in another process.[^bridge]

[^painter]: MetalPainter
[^bridge]: MetalPaintingBridge
[^api]: MetalPaintingAPI
[^provider]: MetalServiceProvider
[^config]: config/metal.php
