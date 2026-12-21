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
* Stencil modes are depth-stencil states, kept by mode. A scissor is set in whole pixels; clearing a rectangle is a pass that loads, then draws a cleared copy over it.
* Clip space has y up and rows start at the top, which the two orientation hooks answer.

# Threads
* The bridge answers `leavesMainThread()` true and `leavesProcess()` false: a device and its drawables are used from any thread, and a layer's address means nothing in another process.[^bridge]

[^painter]: MetalPainter
[^bridge]: MetalPaintingBridge
[^api]: MetalPaintingAPI
[^provider]: MetalServiceProvider
[^config]: config/metal.php
