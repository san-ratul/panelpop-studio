<script setup>
/**
 * Generic selectable option card used by the guided Video Configuration
 * steps (visual style, audio workflow, language). Radio semantics: place
 * cards inside a container with role="radiogroup"; each card exposes
 * role="radio" + aria-checked and is a real button so Enter/Space work.
 * Selected state is communicated by more than colour (badge + check icon).
 */
defineProps({
    selected: {
        type: Boolean,
        default: false,
    },
    badge: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['select']);
</script>

<template>
    <button
        type="button"
        role="radio"
        :aria-checked="selected ? 'true' : 'false'"
        class="group relative flex h-full w-full flex-col gap-2 rounded-xl border bg-white p-3 text-left transition focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
        :class="selected
            ? 'border-indigo-500 ring-2 ring-indigo-500/30 bg-indigo-50/40'
            : 'border-gray-200 hover:border-indigo-300 hover:bg-gray-50'"
        @click="emit('select')"
    >
        <slot name="preview" />
        <span class="flex items-start justify-between gap-2">
            <span class="min-w-0">
                <span class="flex items-center gap-1.5">
                    <span class="truncate text-sm font-semibold text-gray-900"><slot name="title" /></span>
                    <svg
                        v-if="selected"
                        xmlns="http://www.w3.org/2000/svg"
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        aria-hidden="true"
                        class="h-4 w-4 shrink-0 text-indigo-600"
                    >
                        <path
                            fill-rule="evenodd"
                            d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z"
                            clip-rule="evenodd"
                        />
                    </svg>
                </span>
                <span
                    v-if="$slots.description"
                    class="mt-0.5 line-clamp-3 block text-xs leading-snug text-gray-500"
                >
                    <slot name="description" />
                </span>
            </span>
            <span
                v-if="badge !== ''"
                class="shrink-0 rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-gray-600"
            >
                {{ badge }}
            </span>
        </span>
    </button>
</template>
