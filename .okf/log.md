# Log

## 2026-12-26

* **Version**: 0.12.1 in composer.json. The package code is the same as 0.12.0.
* **CI**: one Sequoia job runs all six PHPs, on the runner `RUNNER_MACOS_15` names. The extensions come from php-io-extensions/tap and are no longer built from their branches. The Tahoe jobs are removed. The offscreen suite passed on all six PHPs on a Mac. [testing](runbooks/testing.md)

## 2026-12-21

* **Independent Metal tests** use native AppKit, Blend2D, glslang and SPIRV-Cross through test fixtures. On PHP 8.4 Sequoia, three offscreen tests passed on NTS with one thread skip, all four passed on ZTS and the separate ZTS window test passed. CI now covers twelve combinations, reuses verified development commits on main, cancels superseded runs and ignores tags. See [testing](runbooks/testing.md).

* **0.12.0**: promoted with venusian/topside and venusian/framework 0.12. Requires `ext-metal`, `ext-appkit`, `venusian-surface/*` and `venusian-voyager/*` at ^0.12.0; Pest 5; CI clones the 0.12.x branches. [testing](runbooks/testing.md)

## 2026-12-17

* **Text**: the suite draws a line Blend2D set and compares it with Blend2D's own frame, within 1 in 255. Passes on the Mac, PHP 8.4 ZTS, inline and on a painting thread. [testing](runbooks/testing.md)
* **0.11.6**: the `metal` painting library for topside's Painting, on ext-metal and ext-appkit. `MetalPainter` extends topside's `ShaderPainter` and fills its hooks: targets, textures, meshes, passes, one draw, copy, show and read back. Offscreen into memory, or on a layer handed as a `NativeHandle`. [painter](architecture/painter.md)
* Every shared painting scene passes offscreen, inline and on a painting thread, drawn with topside's `RoleShaders` from GLSL 450 through `glslang` and `spirv-cross`. A caller's own shader draws three instanced squares, each from its own texture, the third a capture of the frame. 3 passed on Homebrew PHP 8.4 ZTS; 2 passed and the thread test skipped on NTS. [testing](runbooks/testing.md)
* The thread route needed topside `91fc4d0`: a painting thread takes its bridge class, config and fonts as one serialized string. parallel 1.2.15 hands every thread one shared copy of a string, and a class name looked up through such a copy resolved to another class on the thread.
* **On a window**: `tests/Feature/MetalOnWindowTest.php` passed on the Mac, Homebrew PHP 8.4 ZTS: one AppKit window staged with a `ShaderSurface`, the painter's `CAMetalLayer` added beneath the content view's layer, two frames shown, and the layer taken out at release with nothing logged. [testing](runbooks/testing.md)
* **On a panel**: a `DisplayApplication` with `WiredPanelShell`, `painting.default` `metal`, compilers `glslang,spirv-cross` and muxers `pixman,lvgl` painted a gradient, a moving disc and a translucent bar offscreen and presented each frame on a 240×240 GC9A01 over an FT232H at 30 MHz, on the Mac with PHP 8.4 ZTS. 300 of 300 frames presented, 25.5 a second. Submit to painted: avg 1.67, p50 1.50, p95 2.62 ms. Mux and send: avg 37.18, p50 36.79, p95 39.33 ms; the gradient repaints the whole frame, and a whole frame is 37 ms on that wire. [testing](runbooks/testing.md)
* **On a panel, partial frames**: the same application drawing a gauge as an application would: a face recorded once and replayed with `drawBuffer()` (a radial gradient, a ring, 61 stroked ticks), a 60 Hz loop timer, one frame in flight, and each frame naming the needle's old and new bounds and the level bar when it changes. 20 s on the GC9A01 over the FT232H: 1185 of 1189 ticks painted and presented, 59.2 frames a second, 4 ticks skipped while a frame was in flight. Submit to painted: avg 4.94, p50 4.81, p95 5.36 ms. Mux and send: avg 5.29, p50 4.82, p95 10.91 ms. Share of the panel sent: avg 8.9 %, p95 23.5 %; a shader painter repaints one rectangle, the bounds of what changed. The first frame is whole: 37 ms. [testing](runbooks/testing.md)
* Created the bundle. README, SECURITY.md and AGENTS.md in the house style; `.github/workflows/tests.yml`.
