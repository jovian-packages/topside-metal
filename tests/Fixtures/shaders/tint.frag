#version 450

/* What the texture holds there, each channel times the draw's scale. */

layout(std140, set = 0, binding = 0) uniform Values {
    vec4 scale;
} values;

layout(set = 0, binding = 1) uniform sampler2D source;

layout(location = 0) in vec2 v_at;

layout(location = 0) out vec4 out_color;

void main() {
    out_color = texture(source, v_at) * values.scale;
}
