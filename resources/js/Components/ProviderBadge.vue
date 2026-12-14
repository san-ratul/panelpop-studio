<script setup>
import { computed } from 'vue';

const props = defineProps({
    // {provider, model, label, local} — resolved by the controller through
    // the standard provider precedence. Null renders nothing.
    info: {
        type: Object,
        default: null,
    },
    label: {
        type: String,
        default: '',
    },
});

const badgeText = computed(() => {
    if (!props.info) return null;

    const model = props.info.model ?? props.info.provider;
    const prefix = props.info.local ? 'Local' : 'Cloud';

    return props.label ? `${prefix}: ${model}` : `${prefix}: ${model}`;
});

const tooltip = computed(() => {
    if (!props.info) return '';

    const base = `Provider "${props.info.label ?? props.info.provider}" (${props.info.local ? 'local GPU inference, no cloud cost' : 'paid cloud API'})`;

    return props.label ? `${base} — ${props.label}` : base;
});
</script>

<template>
    <span
        v-if="badgeText"
        class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
        :class="info?.local ? 'bg-emerald-50 text-emerald-700' : 'bg-indigo-50 text-indigo-700'"
        :title="tooltip"
    >
        {{ badgeText }}
    </span>
</template>
