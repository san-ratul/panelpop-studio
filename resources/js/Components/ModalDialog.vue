<script setup>
import { onBeforeUnmount, onMounted } from 'vue';

/**
 * Generic accessible modal dialog, teleported to <body>.
 *
 * Render it under a v-if (mount = open, unmount = closed): mounting locks
 * body scroll and wires the Escape key; unmounting restores both. The
 * backdrop click and the header close button emit "close" — the parent owns
 * the open state.
 */
defineProps({
    /** Accessible dialog name and header heading. */
    title: {
        type: String,
        required: true,
    },
    /** Tailwind max-width class for the panel. */
    maxWidth: {
        type: String,
        default: 'max-w-3xl',
    },
});

const emit = defineEmits(['close']);

function onKeydown(event) {
    if (event.key === 'Escape') {
        emit('close');
    }
}

const previousOverflow = document.body.style.overflow;

onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    document.body.style.overflow = 'hidden';
});

onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown);
    document.body.style.overflow = previousOverflow;
});
</script>

<template>
    <Teleport to="body">
        <div
            role="dialog"
            aria-modal="true"
            :aria-label="title"
            class="fixed inset-0 z-50 overflow-y-auto"
        >
            <div
                class="fixed inset-0 bg-gray-900/50"
                aria-hidden="true"
                @click="emit('close')"
            />
            <div
                class="relative mx-auto my-8 w-full px-4 sm:my-16 sm:px-6"
                :class="maxWidth"
            >
                <div class="rounded-xl bg-white shadow-xl">
                    <header class="flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 sm:px-5">
                        <h2 class="text-base font-semibold text-gray-900">
                            {{ title }}
                        </h2>
                        <button
                            type="button"
                            class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
                            aria-label="Close"
                            @click="emit('close')"
                        >
                            <svg
                                xmlns="http://www.w3.org/2000/svg"
                                fill="none"
                                viewBox="0 0 24 24"
                                stroke-width="1.5"
                                stroke="currentColor"
                                aria-hidden="true"
                                class="h-5 w-5"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    d="M6 18 18 6M6 6l12 12"
                                />
                            </svg>
                        </button>
                    </header>
                    <div class="px-4 py-4 sm:px-5">
                        <slot />
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
