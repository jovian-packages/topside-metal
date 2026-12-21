# Agent guidance — jovian/topside-metal

1. **Read [`.okf/index.md`](.okf/index.md) first.** Open only the concepts the change touches.
2. **The contract is Topside's** (`Surface\Painting\Shading\ShaderPainter` and its hooks, `Surface\Contracts\Painting\Shading\*`). Ask before assuming a change to it. See [the painter notes](.okf/architecture/painter.md).
3. **This package ships no shaders.** A painter draws with the shaders of the sets it is handed, in the language config names (`msl`). It compiles nothing but MSL, through Metal's own compiler.
4. **Metal's defaults.** Follow the native calls documented for each hook in the painter notes. Present with `presentDrawable` without waiting on the display.
5. **A layer is changed inside a transaction.** Adding, sizing and removing the painter's `CAMetalLayer` sits between `CATransaction::begin()` and `commit()`, so a painter may run off the main thread. The bridge answers `leavesMainThread()` true and `leavesProcess()` false.
6. **Keep dependencies independent.** Use the Surface and Voyager components in Composer, ext-metal and ext-appkit. Keep other Jovian packages out of runtime, development and CI. Use the native extension stubs for signatures. Discuss missing bindings with Angel before editing any extension.
7. **Preserve application behaviour in the tests.** Use Topside's shared scenes and role shaders. Keep native test helpers under `tests/Fixtures` and out of production autoloading. Preserve binding numbers, glyph storage lifetimes, independent pixel comparisons and thread-side compilation. Avoid machine-specific expectations and performance thresholds.
8. **Run the suite in a disposable copy.** Follow [the runbook](.okf/runbooks/testing.md). The default suite opens no windows. Run the single window test alone with Angel's go-ahead. Leave no generated vendor directory, lock file or scratch files in this repository.
9. **Keep CI consistent.** Preserve the 12 Sequoia/Tahoe jobs, branch-only pushes, cancellation of superseded runs and exact-commit reuse on main. Run the full matrix on manual dispatch and whenever prior success cannot be verified. Keep publishing separate.
10. **Maintain the house files.** This package follows Topside 0.12. Update the README, relevant knowledge notes and log when behaviour changes. Update SECURITY.md when the package's access to data or native resources changes.
