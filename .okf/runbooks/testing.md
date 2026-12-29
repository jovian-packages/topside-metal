---
type: Runbook
title: Testing
description: Verify Metal scenes, text, thread routing and custom draws in an isolated checkout on macOS.
resource: tests/
tags: [metal, pest]
status: draft
generated: { by: codex, at: 2026-12-21T15:57:23+00:00 }
sources:
  - id: test
    resource: tests/Unit/MetalPainterTest.php
    title: MetalPainterTest
  - id: fixtures
    resource: tests/Fixtures/
    title: scene-check.php, routed-scenes.php, shaders/
  - id: ci
    resource: .github/workflows/tests.yml
    title: tests.yml
---
# Offscreen suite

Use a Metal-capable macOS session. Load the 0.12 releases of appkit, metal, glslang, spirv_cross, blend2d and posi for the PHP build under test. Load parallel on ZTS. Start in the package root and use a fresh workbench for each build.

```bash
workbench="$(mktemp -d)"
cp -R composer.json phpunit.xml src config tests "$workbench/"
cd "$workbench"
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

Composer resolves Topside and the framework from their published packages. No sibling checkouts are needed. Repeat with the other PHP build, then discard the workbenches. Keep vendor files and lock files out of the source tree.

The eleven tests cover targets of a caller's own shape inline and on a thread, shared scenes with and without depth asked for, text, painting on a thread, a shader set taken by promise on a thread, a package's drawer on a thread, a caller's custom shader, depth with culling and indices, and how a texture is read. The four thread tests run in a child process and skip when parallel is absent.[^test]

The test provider translates Topside's GLSL 450 role shaders through glslang and SPIRV-Cross to MSL. It preserves binding numbers and registers the compiler for the painting thread. SceneCheck reads back frames through posi. The text fixture shapes Helvetica with Blend2D and compares Metal's masked text with a direct Blend2D render within one level per channel.[^fixtures]

# Window test

With Angel's approval, run this test alone in the workbench. It opens one native AppKit window, checks two distinct frames and verifies that releasing the painter restores the host's original sublayers in order.

```bash
php -d memory_limit=128M vendor/bin/pest tests/Feature/MetalOnWindowTest.php
```

# One window, through a route

With Angel's go-ahead, run `php -d memory_limit=128M vendor/bin/pest tests/Feature/MetalOnWindowRoutedTest.php` alone in the workbench. It stages one borderless window, makes its painter through the router on a painting thread where ext-parallel is loaded and inline where not, paints a whole red frame and then a green rectangle over a quarter of it, and reads the window's picture each time with the system's capture of one window by its number. It skips when the system captures nothing, as it does for a process not allowed to record the screen.

# CI

One Sequoia job runs the offscreen suite on PHP 8.4, 8.5 and 8.6, NTS and ZTS, through `.github/scripts/cells.sh`. It runs on the runner the variable `RUNNER_MACOS_15` names. Pull requests, and every run while the variable is unset, use Blacksmith. The six extensions of `composer.json` come from php-io-extensions/tap, with parallel for ZTS. The painting-thread test skips on NTS; a skip on ZTS fails that PHP. Every PHP runs even after one fails. A main push can reuse the latest successful default-branch push result only when the latest run for that exact commit succeeded. Otherwise the job runs. Pull requests and manual runs always request it. Superseded runs are cancelled per event and ref. Tags skip this workflow.[^ci]

# Optional hardware smoke run

* A panel smoke run is an application, not a test file: a `DisplayApplication` whose shell is `WiredPanelShell`, with `WIRED_PANEL_CIRCUIT=gc9a01`, `DEFAULT_PAINTING_ENGINE=metal`, `SHADER_COMPILERS=glslang,spirv-cross`, `PIXEL_MUXERS=pixman,lvgl`, the circuit's wiring in `config/circuits/gc9a01.php` (driver `ftdi`, device `ft232h`, 30 MHz), a provider that registers a shader set and names it in `painting.shaders`, and the providers of ScrapyardIO, `scrapyard-ftdi`, `gc9a01`, the two muxers, the two compilers and this package. It needs ext-ftdi, ext-pixman and ext-lvgl as well. `displayed()` prepares a painter for the surface's geometry and presents each painted frame on the surface.

[^test]: MetalPainterTest
[^fixtures]: See tests/Fixtures for the compiler, text bridge and scene setup.
[^ci]: tests.yml
