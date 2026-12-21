#version 450

/* Each instance reads the one of three textures it names, tinted by its colour. */

layout(set = 0, binding = 1) uniform sampler2D first;
layout(set = 0, binding = 2) uniform sampler2D second;
layout(set = 0, binding = 3) uniform sampler2D third;

layout(location = 0) in vec2 v_at;
layout(location = 1) in vec4 v_color;
layout(location = 2) flat in uint v_texture;

layout(location = 0) out vec4 out_color;

void main() {
    vec4 texel = v_texture == 0u ? texture(first, v_at) : (v_texture == 1u ? texture(second, v_at) : texture(third, v_at));

    out_color = texel * v_color;
}
