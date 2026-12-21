#version 450

/* A caller's own shader, with no role: one square for each instance, placed by the corner's index. */

layout(std140, set = 0, binding = 0) uniform Values {
    vec4 half_size;
} values;

layout(location = 0) in vec2 i_center;
layout(location = 1) in vec4 i_color;
layout(location = 2) in uint i_texture;

layout(location = 0) out vec2 v_at;
layout(location = 1) out vec4 v_color;
layout(location = 2) flat out uint v_texture;

void main() {
    vec2 corner = vec2(float(gl_VertexIndex & 1), float(gl_VertexIndex >> 1));

    v_at = corner;
    v_color = i_color;
    v_texture = i_texture;
    gl_Position = vec4(i_center + (corner * 2.0 - 1.0) * values.half_size.xy, 0.0, 1.0);
}
