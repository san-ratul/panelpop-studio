<script setup>
/**
 * Horizontal stepper for the guided Video Configuration flow: numbered
 * steps, the completed ones check-marked, any step clickable to jump.
 * Purely navigational — all state stays in the page's form.
 */
defineProps({
    steps: {
        type: Array,
        required: true,
    },
    current: {
        type: Number,
        required: true,
    },
});

const emit = defineEmits(['navigate']);

function isDone(step, current) {
    return step.index < current;
}
</script>

<template>
    <ol
        class="flex flex-wrap items-center gap-x-2 gap-y-2"
        aria-label="Configuration steps"
    >
        <li
            v-for="step in steps"
            :key="step.id"
            class="flex items-center gap-2"
        >
            <button
                type="button"
                class="flex items-center gap-2 rounded-full px-3 py-1.5 text-sm font-medium transition focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                :class="step.index === current
                    ? 'bg-indigo-600 text-white shadow-sm'
                    : isDone(step, current)
                        ? 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100'
                        : 'bg-gray-100 text-gray-500 hover:bg-gray-200'"
                :aria-current="step.index === current ? 'step' : undefined"
                @click="emit('navigate', step.index)"
            >
                <span
                    class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs font-bold"
                    :class="step.index === current
                        ? 'bg-white/20 text-white'
                        : isDone(step, current)
                            ? 'bg-indigo-600 text-white'
                            : 'bg-white text-gray-500 ring-1 ring-gray-200'"
                    aria-hidden="true"
                >
                    <svg
                        v-if="isDone(step, current) && step.index !== current"
                        xmlns="http://www.w3.org/2000/svg"
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        class="h-3 w-3"
                    >
                        <path
                            fill-rule="evenodd"
                            d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z"
                            clip-rule="evenodd"
                        />
                    </svg>
                    <template v-else>{{ step.index }}</template>
                </span>
                {{ step.label }}
            </button>
            <span
                v-if="step.index < steps.length"
                class="h-px w-4 bg-gray-300"
                aria-hidden="true"
            />
        </li>
    </ol>
</template>
