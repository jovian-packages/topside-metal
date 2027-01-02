# jovian/topside-metal

Draw [Venusian Topside](https://github.com/VenusianPHP/topside) command buffers and custom meshes with Metal on macOS. The `metal` painter can present frames on a window's Cocoa layer or copy pixels into memory for a display or panel.

## Requirements

- A macOS session with a Metal device and PHP `~8.4.27 || ^8.5.12`, NTS or ZTS.
- [ext-metal](https://github.com/php-io-extensions/metal) and [ext-appkit](https://github.com/php-io-extensions/appkit), both `^0.12.0`. AppKit supplies the native layer and transaction APIs. No other Jovian package is required.
- An application shader set for the drawing roles you use. Supply Metal Shading Language (MSL) directly or configure Topside compilers that translate your sources to MSL. The reference shaders in the tests are for verification only.

## Install

For Homebrew PHP 8.4 NTS on Apple silicon, install both native extensions. Match the [formula names](https://github.com/php-io-extensions/homebrew-tap) to your PHP series and thread mode.

```bash
brew install php-io-extensions/tap/php8.4-appkit php-io-extensions/tap/php8.4-metal
php --ri appkit
php --ri metal
```

Once the 0.12 release is available on Packagist, run the following in your Topside application.

```bash
composer require jovian/topside-metal:^0.12.0
```

Venusian discovers [MetalServiceProvider](src/Providers/MetalServiceProvider.php) through Composer. Set `DEFAULT_PAINTING_ENGINE=metal` in the application's `.env`.

## Usage

With Topside's painting service running and your shader set registered in `painting.shaders`, prepare a painter on an attached `ShaderSurface`. The host supplies a `COCOA_LAYER` handle. The example uses the application's event loop to await the frame.

```php
use Surface\Drawing\CommandBuffer;
use Surface\Painting\Painting;

$painter = Painting::painter('main');
if (!$painter?->prepareOn($surface)) {
    throw new RuntimeException('Metal could not prepare the surface.');
}

$frame = new CommandBuffer();
$frame->paint(0xFF112233);
$frame->fillRect(40.0, 40.0, 120.0, 80.0, 0xFFFFCC00);
$frame->finish();

$result = $loop->await($painter->submit($frame));
```

For offscreen output, call `$painter->prepare($geometry, $format)` instead of `prepareOn()`. Read `$painter->memory()` after a successful frame. A painter presenting directly on a layer returns no pixel memory.

## Config

| Setting | Purpose |
|---|---|
| `painting.default` | Select `metal` as the painting library. |
| `painting.libraries.metal.language` | Name used for MSL. [config/metal.php](config/metal.php) reads `METAL_SHADING_LANGUAGE` and defaults to `msl`. |
| `painting.shaders` | Map application shader set names to `whole` or `lazily`. |
| `painting.compilers` | List registered compiler drivers in preference order when translating sources. |
| `painting.text` | Select a library that sets text and supplies the shapes of its glyphs, such as `harfbuzz`. |

## Behaviour

- **Targets.** Metal resolves a four-sample BGRA8 colour target with an 8-bit stencil. Offscreen, it copies the repainted areas into ARGB8888 or XRGB8888 memory.
- **Layers.** The painter uses an existing `CAMetalLayer` or adds one beneath the host layer. It presents with `presentDrawable`. The last target using a painter-created layer removes it on release.
- **Shaders.** Binding `b` maps to Metal's `buffer(b)`, `texture(b)` or `sampler(b)`. Vertex or instance data uses buffer 30. The native painter supports custom draws through `mesh()`, `data()`, `indices()`, `update()`, `draw()`, `capture()`, `offscreen()`, `target()` and `into()`. A target is of the caller's own shape: its size, up to 8 colours in `BGRA_8`, `RGBA_16_FLOAT` or `R_8`, depth of its own that a later draw may read, and 1 or 4 samples. A draw may test and write depth, cull by facing and draw through indices; mesh data may come from memory by address. Depth needs `PAINTING_DEPTH=true`. On a painting thread these calls are made by a drawer the application names in `config.painting.drawers`, which a recording reaches with `drawWith()`.
- **Text.** The painter makes each glyph's pixels on the graphics card. The library `config.painting.text` names sets the text and hands over the shapes of its glyphs, which are uploaded once, and its font shader; [jovian/topside-harfbuzz](https://github.com/jovian-packages/topside-harfbuzz) is one. A line that moves, turns or grows is drawn from what is there already. A library that supplies no shapes, such as `blend2d`, draws no text here, and the reason is logged.
- **Execution.** Painting can run inline or on a painting thread. Layer addresses belong to the current process, so the bridge refuses process routing.
- **Fallbacks.** NORMAL, SCREEN and ADD use native blend factors. Other blend modes fall back to NORMAL and are logged once. A missing role draws nothing and is logged. Compilation failures include Metal's error.

## Testing

In a [disposable copy](.okf/runbooks/testing.md) of the checkout, also load `ext-posi`, `ext-glslang` and `ext-spirv_cross` from the 0.12 line. Load `ext-parallel` on ZTS to exercise the painting thread.

```bash
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

The default suite runs offscreen. The [testing runbook](.okf/runbooks/testing.md) covers the separate window test and the [CI job](.github/workflows/tests.yml). See [SECURITY.md](SECURITY.md) for private reporting and [LICENSE](LICENSE) for the MIT license.
