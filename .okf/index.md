---
okf_version: "0.2"
---

# jovian/topside-metal

* [Painter](architecture/painter.md) - MetalPainter fills topside's shader painter hooks with Metal: multisampled targets offscreen or on a layer, MSL compiled by Metal, bindings by number, frames shown with presentDrawable or copied into memory; the bridge lets painters leave the main thread, never the process.

# Runbooks

* [Testing](runbooks/testing.md) - Run shared scenes, text and custom shaders offscreen with native test fixtures, check the ZTS painting thread and run the separate AppKit window test. Includes CI and panel smoke instructions.
