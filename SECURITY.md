# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories. Fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Use **Report a vulnerability** on this repository's **Security** tab to report it privately. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development. Before 1.0 there is no response-time commitment.

## Security model

- **Shader sources.** The application chooses the shader sets. Metal compiles the MSL it receives, including output from configured compilers. Treat shader code and compiler configuration as trusted application inputs. The painter provides no sandbox for user-supplied shaders.
- **Mesh memory.** A mesh or index set given as a span is read from the address and for the length the caller supplies, once, as it is uploaded. Keep that memory valid until the call returns, and take addresses only from this process.
- **Pixel memory.** The painter reads image rows and writes offscreen frames using the addresses, dimensions and pitches supplied by the caller. Keep each buffer large enough and alive until rendering finishes, including when submitting work to a painting thread.
- **Native handles.** A Cocoa layer address must belong to this process. Keep the host layer alive until the painter releases its target. Never accept native addresses from a file or remote input.
- **Meshes.** Topside checks record sizes and layout strides. The application remains responsible for matching its vertex layout, resource bindings and packed values to the shader.
- **Reporting.** Include the PHP version and thread mode, macOS version, extension versions and whether the target was memory or a layer. Use a minimal shader and synthetic pixels in place of private application assets.
