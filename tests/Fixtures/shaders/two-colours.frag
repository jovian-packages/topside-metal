#version 450

/* Writes two colours in one draw: the vertex's colour to the first, and a half to the second. */

layout(location = 0) in vec4 v_color;

layout(location = 0) out vec4 out_color;
layout(location = 1) out vec4 out_second;

void main() {
    out_color = v_color;
    out_second = vec4(0.5, 0.0, 0.0, 1.0);
}
