#version 450

/*
 * A caller's own shader, with no role: each vertex is a place in clip space and a place in the
 * texture the fragment stage reads.
 */

layout(std140, set = 0, binding = 0) uniform Values {
    vec4 scale;
} values;

layout(location = 0) in vec2 i_position;
layout(location = 1) in vec2 i_at;

layout(location = 0) out vec2 v_at;

void main() {
    v_at = i_at;
    gl_Position = vec4(i_position, 0.0, 1.0);
}
