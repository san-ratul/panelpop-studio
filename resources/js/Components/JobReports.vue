<script setup>
import { computed, ref } from 'vue';
import ModalDialog from '@/Components/ModalDialog.vue';

/**
 * "Reports" button + modal for background job activity (generation queues,
 * reference images, pipeline stages …).
 *
 * The job rows themselves are passed through the slot (pages keep their own
 * markup); this component owns the entry point: a Reports button with the
 * running/failed/warning counts rendered below it whenever there is anything
 * noteworthy, and the slot shown inside a modal on click.
 */
const props = defineProps({
    /** Modal heading. */
    title: {
        type: String,
        required: true,
    },
    /** Button label. */
    buttonLabel: {
        type: String,
        default: 'Reports',
    },
    /** Jobs currently queued/running — shown as a live count. */
    activeCount: {
        type: Number,
        default: 0,
    },
    /** Failed jobs — red count. */
    errorCount: {
        type: Number,
        default: 0,
    },
    /** Succeeded-with-warning jobs (e.g. safety-adjusted prompts) — amber count. */
    warningCount: {
        type: Number,
        default: 0,
    },
    /** Horizontal alignment of the button + counts inside the parent row. */
    align: {
        type: String,
        default: 'start',
    },
});

const open = ref(false);

const hasCounts = computed(() => props.activeCount > 0 || props.errorCount > 0 || props.warningCount > 0);
</script>

<template>
    <div
        class="inline-flex flex-col gap-1"
        :class="align === 'end' ? 'items-end' : 'items-start'"
    >
        <button
            type="button"
            class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 shadow-xs hover:bg-gray-50 hover:text-gray-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
            aria-haspopup="dialog"
            :aria-expanded="open ? 'true' : 'false'"
            data-testid="reports-button"
            @click="open = true"
        >
            <svg
                xmlns="http://www.w3.org/2000/svg"
                fill="none"
                viewBox="0 0 24 24"
                stroke-width="1.5"
                stroke="currentColor"
                aria-hidden="true"
                class="h-4 w-4"
            >
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25ZM6.75 12h.008v.008H6.75V12Zm0 3h.008v.008H6.75V15Zm0 3h.008v.008H6.75V18Z"
                />
            </svg>
            {{ buttonLabel }}
            <span
                v-if="errorCount > 0"
                class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-red-600 px-1.5 text-xs font-bold text-white"
            >
                {{ errorCount }}
            </span>
            <span
                v-else-if="warningCount > 0"
                class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-amber-500 px-1.5 text-xs font-bold text-white"
            >
                {{ warningCount }}
            </span>
        </button>
        <p
            v-if="hasCounts"
            class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs"
            data-testid="reports-counts"
        >
            <span
                v-if="activeCount > 0"
                class="font-medium text-indigo-600"
            >
                {{ activeCount }} running
            </span>
            <span
                v-if="errorCount > 0"
                class="font-medium text-red-600"
            >
                {{ errorCount }} failed
            </span>
            <span
                v-if="warningCount > 0"
                class="font-medium text-amber-600"
            >
                {{ warningCount }} warning{{ warningCount === 1 ? '' : 's' }}
            </span>
        </p>
        <ModalDialog
            v-if="open"
            :title="title"
            @close="open = false"
        >
            <slot />
        </ModalDialog>
    </div>
</template>
