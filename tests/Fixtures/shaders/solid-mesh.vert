#version 450

/*
 * A caller's own shader, with no role: each vertex is a place in clip space, depth included, and a
 * colour.
 */

layout(location = 0) in vec3 i_position;
layout(location = 1) in vec4 i_color;

layout(location = 0) out vec4 v_color;

void main() {
    v_color = i_color;
    gl_Position = vec4(i_position, 1.0);
}
