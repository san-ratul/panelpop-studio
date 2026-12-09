<script setup>
/**
 * Hand-drawn inline SVG style swatches for the visual-style picker: each
 * supported catalog style (config/catalog.php visual_styles) gets a small
 * animated-looking illustrative frame so users can SEE the difference
 * between styles before selecting. Self-contained vector art — no external
 * media, nothing that can break. Unknown values fall back to a generic
 * film frame, so custom stored styles stay selectable.
 */
defineProps({
    value: {
        type: String,
        required: true,
    },
    label: {
        type: String,
        required: true,
    },
});
</script>

<template>
    <div
        class="pointer-events-none h-24 w-full overflow-hidden rounded-lg border border-black/5"
        aria-hidden="true"
    >
        <!-- Anime -->
        <svg
            v-if="value === 'anime'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <defs>
                <linearGradient
                    id="anime-sky"
                    x1="0"
                    y1="0"
                    x2="1"
                    y2="1"
                >
                    <stop
                        offset="0"
                        stop-color="#fbcfe8"
                    />
                    <stop
                        offset="1"
                        stop-color="#c7d2fe"
                    />
                </linearGradient>
            </defs>
            <rect
                width="160"
                height="90"
                fill="url(#anime-sky)"
            />
            <circle
                cx="128"
                cy="20"
                r="10"
                fill="#fef3c7"
                stroke="#f59e0b"
                stroke-width="1.5"
            />
            <g
                stroke="#a5b4fc"
                stroke-width="1.4"
                stroke-linecap="round"
                opacity="0.8"
            >
                <path d="M4 14 H 52" />
                <path d="M10 24 H 44" />
                <path d="M2 34 H 38" />
            </g>
            <g
                class="pp-sway"
                style="transform-origin: 80px 90px"
            >
                <path
                    d="M52 88 C52 62 60 44 80 44 C100 44 108 62 108 88 Z"
                    fill="#818cf8"
                />
                <circle
                    cx="80"
                    cy="30"
                    r="16"
                    fill="#fff1f2"
                    stroke="#312e81"
                    stroke-width="1.6"
                />
                <path
                    d="M62 26 C66 12 94 12 98 26 C90 22 70 22 62 26 Z"
                    fill="#312e81"
                />
                <path
                    d="M58 24 L44 18 L58 20 Z"
                    fill="#312e81"
                />
                <path
                    d="M102 24 L116 18 L102 20 Z"
                    fill="#312e81"
                />
                <ellipse
                    cx="72"
                    cy="31"
                    rx="4.4"
                    ry="5.4"
                    fill="#fff"
                    stroke="#312e81"
                    stroke-width="1.3"
                />
                <ellipse
                    cx="88"
                    cy="31"
                    rx="4.4"
                    ry="5.4"
                    fill="#fff"
                    stroke="#312e81"
                    stroke-width="1.3"
                />
                <circle
                    cx="72.6"
                    cy="32"
                    r="2.1"
                    fill="#1e1b4b"
                />
                <circle
                    cx="88.6"
                    cy="32"
                    r="2.1"
                    fill="#1e1b4b"
                />
                <circle
                    cx="73.6"
                    cy="30.6"
                    r="0.8"
                    fill="#fff"
                />
                <circle
                    cx="89.6"
                    cy="30.6"
                    r="0.8"
                    fill="#fff"
                />
                <path
                    d="M76 40 Q80 43 84 40"
                    stroke="#be123c"
                    stroke-width="1.4"
                    fill="none"
                    stroke-linecap="round"
                />
            </g>
        </svg>

        <!-- Simple 2D cartoon -->
        <svg
            v-else-if="value === 'simple_2d_cartoon'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#dbeafe"
            />
            <ellipse
                cx="34"
                cy="74"
                rx="60"
                ry="22"
                fill="#86efac"
            />
            <circle
                cx="130"
                cy="18"
                r="9"
                fill="#fde047"
            />
            <g class="pp-bob">
                <rect
                    x="62"
                    y="42"
                    width="36"
                    height="30"
                    rx="10"
                    fill="#38bdf8"
                />
                <circle
                    cx="80"
                    cy="32"
                    r="13"
                    fill="#fcd9b8"
                />
                <circle
                    cx="75.5"
                    cy="31"
                    r="1.7"
                    fill="#1e293b"
                />
                <circle
                    cx="84.5"
                    cy="31"
                    r="1.7"
                    fill="#1e293b"
                />
                <path
                    d="M75 37 Q80 41 85 37"
                    stroke="#1e293b"
                    stroke-width="1.4"
                    fill="none"
                    stroke-linecap="round"
                />
            </g>
            <path
                d="M18 30 q6 -8 12 0 q6 -8 12 0"
                stroke="#93c5fd"
                stroke-width="2"
                fill="none"
                stroke-linecap="round"
            />
        </svg>

        <!-- Animated 2D cartoon -->
        <svg
            v-else-if="value === 'animated_2d_cartoon'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#fae8ff"
            />
            <ellipse
                cx="40"
                cy="78"
                rx="70"
                ry="18"
                fill="#e9d5ff"
            />
            <g
                stroke="#c084fc"
                stroke-width="2"
                stroke-linecap="round"
            >
                <path d="M20 26 l14 -6" />
                <path d="M16 38 l15 -3" />
            </g>
            <g class="pp-run">
                <circle
                    cx="86"
                    cy="30"
                    r="12"
                    fill="#fdba74"
                />
                <circle
                    cx="82"
                    cy="29"
                    r="1.6"
                    fill="#431407"
                />
                <circle
                    cx="90"
                    cy="29"
                    r="1.6"
                    fill="#431407"
                />
                <path
                    d="M82 35 Q86 38 90 35"
                    stroke="#431407"
                    stroke-width="1.4"
                    fill="none"
                    stroke-linecap="round"
                />
                <path
                    d="M80 42 C68 50 70 66 84 68 L104 66 C112 60 108 48 96 44 Z"
                    fill="#f97316"
                />
                <path
                    d="M70 64 L58 74"
                    stroke="#f97316"
                    stroke-width="5"
                    stroke-linecap="round"
                />
                <path
                    d="M100 62 L112 70"
                    stroke="#f97316"
                    stroke-width="5"
                    stroke-linecap="round"
                />
            </g>
        </svg>

        <!-- Comic book -->
        <svg
            v-else-if="value === 'comic_book'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <defs>
                <pattern
                    id="comic-halftone"
                    width="8"
                    height="8"
                    patternUnits="userSpaceOnUse"
                >
                    <circle
                        cx="2"
                        cy="2"
                        r="1.4"
                        fill="#fbbf24"
                        opacity="0.85"
                    />
                </pattern>
            </defs>
            <rect
                width="160"
                height="90"
                fill="#38bdf8"
            />
            <rect
                width="160"
                height="90"
                fill="url(#comic-halftone)"
            />
            <g class="pp-pop">
                <path
                    d="M96 18 L124 14 L120 30 L142 30 L112 52 L118 38 L96 38 Z"
                    fill="#fef9c3"
                    stroke="#0c0a09"
                    stroke-width="2"
                    stroke-linejoin="round"
                />
                <path
                    d="M40 88 L40 52 C40 44 46 38 54 38 L96 38 L96 88 Z"
                    fill="#ef4444"
                    stroke="#0c0a09"
                    stroke-width="2.4"
                />
                <circle
                    cx="66"
                    cy="30"
                    r="14"
                    fill="#fcd9b8"
                    stroke="#0c0a09"
                    stroke-width="2.4"
                />
                <path
                    d="M52 26 C56 12 78 12 80 26 C72 21 58 21 52 26 Z"
                    fill="#0c0a09"
                />
                <ellipse
                    cx="61"
                    cy="31"
                    rx="2.2"
                    ry="2.8"
                    fill="#fff"
                />
                <ellipse
                    cx="72"
                    cy="31"
                    rx="2.2"
                    ry="2.8"
                    fill="#fff"
                />
                <circle
                    cx="61"
                    cy="31"
                    r="1.1"
                    fill="#0c0a09"
                />
                <circle
                    cx="72"
                    cy="31"
                    r="1.1"
                    fill="#0c0a09"
                />
                <path
                    d="M62 38 Q66.5 41 71 38"
                    stroke="#0c0a09"
                    stroke-width="1.6"
                    fill="none"
                    stroke-linecap="round"
                />
            </g>
        </svg>

        <!-- Storybook illustration -->
        <svg
            v-else-if="value === 'storybook'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#fef9ec"
            />
            <circle
                cx="126"
                cy="24"
                r="12"
                fill="#fcd34d"
                opacity="0.9"
            />
            <path
                d="M0 66 Q40 44 80 62 T160 58 L160 90 L0 90 Z"
                fill="#bef264"
            />
            <path
                d="M0 76 Q50 62 100 74 T160 72 L160 90 L0 90 Z"
                fill="#a3e635"
            />
            <g class="pp-sway">
                <path
                    d="M112 64 C112 50 116 44 118 40 C120 44 124 50 124 64 Z"
                    fill="#65a30d"
                />
                <path
                    d="M118 64 L118 74"
                    stroke="#854d0e"
                    stroke-width="2.4"
                    stroke-linecap="round"
                />
                <ellipse
                    cx="52"
                    cy="60"
                    rx="16"
                    ry="12"
                    fill="#f9a8d4"
                />
                <circle
                    cx="46"
                    cy="52"
                    r="6"
                    fill="#f9a8d4"
                />
                <path
                    d="M42 46 C44 40 50 40 52 45"
                    stroke="#831843"
                    stroke-width="1.6"
                    fill="none"
                />
                <circle
                    cx="45"
                    cy="52"
                    r="1"
                    fill="#831843"
                />
            </g>
            <g
                stroke="#d6d3d1"
                stroke-width="1"
                opacity="0.7"
            >
                <path d="M14 20 q4 3 8 0" />
                <path d="M24 28 q4 3 8 0" />
            </g>
        </svg>

        <!-- Watercolor -->
        <svg
            v-else-if="value === 'watercolor'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#f8fafc"
            />
            <g opacity="0.75">
                <ellipse
                    cx="44"
                    cy="42"
                    rx="34"
                    ry="26"
                    fill="#a5f3fc"
                />
                <ellipse
                    cx="96"
                    cy="52"
                    rx="38"
                    ry="28"
                    fill="#c4b5fd"
                    opacity="0.8"
                />
                <ellipse
                    cx="128"
                    cy="30"
                    rx="26"
                    ry="20"
                    fill="#fbcfe8"
                    opacity="0.85"
                />
                <ellipse
                    cx="66"
                    cy="70"
                    rx="30"
                    ry="16"
                    fill="#bbf7d0"
                    opacity="0.9"
                />
            </g>
            <g
                stroke="#7c3aed"
                stroke-width="1.6"
                fill="none"
                opacity="0.8"
                stroke-linecap="round"
            >
                <path
                    class="pp-sway"
                    d="M52 62 C50 50 54 44 58 40"
                />
                <path d="M58 40 C62 44 62 50 60 58" />
            </g>
            <circle
                cx="132"
                cy="22"
                r="7"
                fill="#fde68a"
                opacity="0.9"
            />
        </svg>

        <!-- Paper cutout -->
        <svg
            v-else-if="value === 'papercut'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#0ea5e9"
            />
            <g>
                <rect
                    x="-10"
                    y="52"
                    width="180"
                    height="48"
                    fill="#22d3ee"
                />
                <rect
                    x="-10"
                    y="66"
                    width="180"
                    height="40"
                    fill="#2dd4bf"
                />
                <circle
                    cx="34"
                    cy="30"
                    r="14"
                    fill="#fb923c"
                />
                <circle
                    cx="34"
                    cy="30"
                    r="14"
                    fill="#000"
                    opacity="0.12"
                />
                <path
                    d="M84 58 L104 24 L124 58 Z"
                    fill="#f472b6"
                />
                <path
                    d="M84 58 L104 24 L124 58 Z"
                    fill="#000"
                    opacity="0.1"
                />
                <path
                    d="M104 46 L124 18 L146 46 Z"
                    fill="#f97316"
                />
                <g class="pp-pop">
                    <circle
                        cx="58"
                        cy="48"
                        r="11"
                        fill="#fef08a"
                    />
                    <circle
                        cx="54.5"
                        cy="46"
                        r="1.3"
                        fill="#7c2d12"
                    />
                    <circle
                        cx="61.5"
                        cy="46"
                        r="1.3"
                        fill="#7c2d12"
                    />
                    <path
                        d="M55 52 Q58 54 61 52"
                        stroke="#7c2d12"
                        stroke-width="1.2"
                        fill="none"
                        stroke-linecap="round"
                    />
                </g>
            </g>
        </svg>

        <!-- Claymation -->
        <svg
            v-else-if="value === 'claymation'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#e0f2fe"
            />
            <ellipse
                cx="80"
                cy="84"
                rx="64"
                ry="10"
                fill="#bae6fd"
            />
            <g class="pp-bob">
                <ellipse
                    cx="80"
                    cy="64"
                    rx="26"
                    ry="18"
                    fill="#4ade80"
                />
                <ellipse
                    cx="80"
                    cy="64"
                    rx="26"
                    ry="18"
                    fill="#fff"
                    opacity="0.18"
                />
                <circle
                    cx="80"
                    cy="36"
                    r="16"
                    fill="#4ade80"
                />
                <ellipse
                    cx="74"
                    cy="30"
                    rx="6"
                    ry="4"
                    fill="#fff"
                    opacity="0.35"
                />
                <circle
                    cx="75"
                    cy="37"
                    r="2.4"
                    fill="#14532d"
                />
                <circle
                    cx="85"
                    cy="37"
                    r="2.4"
                    fill="#14532d"
                />
                <path
                    d="M76 44 Q80 47 84 44"
                    stroke="#14532d"
                    stroke-width="1.6"
                    fill="none"
                    stroke-linecap="round"
                />
                <ellipse
                    cx="58"
                    cy="66"
                    rx="7"
                    ry="5"
                    fill="#22c55e"
                />
                <ellipse
                    cx="102"
                    cy="66"
                    rx="7"
                    ry="5"
                    fill="#22c55e"
                />
            </g>
        </svg>

        <!-- Pixel art -->
        <svg
            v-else-if="value === 'pixel_art'"
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#1e1b4b"
            />
            <g
                v-for="n in 5"
                :key="n"
                :opacity="0.5"
            >
                <rect
                    v-for="m in 6"
                    :key="m"
                    :x="120 + m * 6"
                    :y="10 + n * 8"
                    width="4"
                    height="4"
                    fill="#fef08a"
                    :opacity="0.4 + ((n * m) % 3) * 0.2"
                />
            </g>
            <g class="pp-pop">
                <rect
                    x="42"
                    y="18"
                    width="8"
                    height="8"
                    fill="#38bdf8"
                />
                <rect
                    x="34"
                    y="26"
                    width="24"
                    height="8"
                    fill="#38bdf8"
                />
                <rect
                    x="34"
                    y="34"
                    width="24"
                    height="8"
                    fill="#0ea5e9"
                />
                <rect
                    x="26"
                    y="42"
                    width="40"
                    height="16"
                    fill="#f97316"
                />
                <rect
                    x="26"
                    y="58"
                    width="12"
                    height="12"
                    fill="#7c3aed"
                />
                <rect
                    x="54"
                    y="58"
                    width="12"
                    height="12"
                    fill="#7c3aed"
                />
                <rect
                    x="38"
                    y="30"
                    width="6"
                    height="6"
                    fill="#fff"
                />
                <rect
                    x="48"
                    y="30"
                    width="6"
                    height="6"
                    fill="#fff"
                />
                <rect
                    x="40"
                    y="31"
                    width="3"
                    height="4"
                    fill="#0c0a09"
                />
                <rect
                    x="50"
                    y="31"
                    width="3"
                    height="4"
                    fill="#0c0a09"
                />
                <rect
                    x="42"
                    y="38"
                    width="9"
                    height="3"
                    fill="#be123c"
                />
            </g>
            <g fill="#fde68a">
                <rect
                    x="120"
                    y="14"
                    width="4"
                    height="4"
                />
                <rect
                    x="132"
                    y="26"
                    width="4"
                    height="4"
                />
                <rect
                    x="140"
                    y="18"
                    width="4"
                    height="4"
                />
            </g>
        </svg>

        <!-- Generic fallback (custom stored styles) -->
        <svg
            v-else
            viewBox="0 0 160 90"
            class="h-full w-full"
        >
            <rect
                width="160"
                height="90"
                fill="#e2e8f0"
            />
            <rect
                x="46"
                y="18"
                width="68"
                height="54"
                rx="6"
                fill="#fff"
                stroke="#94a3b8"
                stroke-width="2"
            />
            <path
                d="M56 60 L74 42 L86 54 L96 46 L106 60 Z"
                fill="#94a3b8"
            />
            <circle
                cx="66"
                cy="34"
                r="5"
                fill="#fbbf24"
            />
        </svg>
    </div>
</template>

<style scoped>
/* Tiny ambient motion — the "demo preview" feel without video assets.
 * Suppressed entirely for users who prefer reduced motion. */
.pp-bob {
    animation: pp-bob 3.2s ease-in-out infinite;
}

.pp-sway {
    animation: pp-sway 4.5s ease-in-out infinite;
    transform-origin: 50% 100%;
}

.pp-run {
    animation: pp-bob 1.6s ease-in-out infinite;
}

.pp-pop {
    animation: pp-pop 2.8s ease-in-out infinite;
}

@keyframes pp-bob {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-3px); }
}

@keyframes pp-sway {
    0%, 100% { transform: rotate(-2deg); }
    50% { transform: rotate(2deg); }
}

@keyframes pp-pop {
    0%, 100% { transform: scale(1); }
    50% { transform: scale(1.04); }
}

@media (prefers-reduced-motion: reduce) {
    .pp-bob,
    .pp-sway,
    .pp-run,
    .pp-pop {
        animation: none;
    }
}
</style>
