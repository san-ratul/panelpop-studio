<script setup>
import { computed, useAttrs, useId, useTemplateRef } from 'vue';
import FormField from './FormField.vue';

defineOptions({ inheritAttrs: false });

const props = defineProps({
    label: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
    error: {
        type: String,
        default: '',
    },
    description: {
        type: String,
        default: '',
    },
    id: {
        type: String,
        default: '',
    },
    modelValue: {
        type: [String, Number],
        default: '',
    },
    clearable: {
        type: Boolean,
        default: true,
    },
});

const emit = defineEmits(['update:modelValue']);

const autoId = useId();

// class/style style the field wrapper; every other attribute belongs to the control.
const attrs = useAttrs();

const rootAttrs = computed(() => ({ class: attrs.class, style: attrs.style }));

const controlAttrs = computed(() => {
    const { class: _class, style: _style, ...rest } = attrs;

    return rest;
});

const inputId = computed(() => props.id || autoId);

const errorId = computed(() => (props.error ? `${inputId.value}-error` : undefined));

const descriptionId = computed(() => (props.description && !props.error ? `${inputId.value}-description` : undefined));

const describedBy = computed(() => errorId.value ?? descriptionId.value);

const hasValue = computed(() => String(props.modelValue ?? '') !== '');

const showClear = computed(() => props.clearable && hasValue);

const input = useTemplateRef('input');

function onInput(event) {
    emit('update:modelValue', event.target.value);
}

function clear() {
    emit('update:modelValue', '');
    input.value?.focus();
}
</script>

<template>
    <FormField
        v-bind="rootAttrs"
        :label="label"
        :html-for="inputId"
        :required="required"
        :error="error"
        :description="description"
        :error-id="errorId"
        :description-id="descriptionId"
    >
        <template v-if="$slots.label" #label>
            <slot name="label" />
        </template>
        <template v-if="$slots.action" #action>
            <slot name="action" />
        </template>
        <template v-if="$slots.description" #description>
            <slot name="description" />
        </template>

        <div class="relative">
            <svg
                xmlns="http://www.w3.org/2000/svg"
                fill="none"
                viewBox="0 0 24 24"
                stroke-width="1.5"
                stroke="currentColor"
                aria-hidden="true"
                class="pointer-events-none absolute inset-y-0 left-3 my-auto h-4 w-4 text-gray-400"
            >
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z"
                />
            </svg>
            <input
                :id="inputId"
                ref="input"
                type="search"
                :value="modelValue"
                class="field-control field-control--search"
                :class="showClear ? 'pr-9' : undefined"
                :required="required || undefined"
                :aria-invalid="error ? 'true' : undefined"
                :aria-describedby="describedBy || undefined"
                @input="onInput"
                v-bind="controlAttrs"
            >
            <button
                v-if="showClear"
                type="button"
                class="absolute inset-y-0 right-0 flex w-9 items-center justify-center rounded-lg text-gray-400 hover:text-gray-600 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                aria-label="Clear search"
                @click="clear"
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
                        d="M6 18 18 6M6 6l12 12"
                    />
                </svg>
            </button>
        </div>
    </FormField>
</template>
