<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import ConfigStepper from '@/Components/ConfigStepper.vue';
import OptionCard from '@/Components/OptionCard.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import TextInput from '@/Components/Form/TextInput.vue';
import VisualStyleSwatch from '@/Components/VisualStyleSwatch.vue';
import { buttonVariants } from '@/Components/Form/buttonVariants.js';
import { createRouteResolver } from '@/route.js';
import { presentationModeDescription, visualStyleDescription } from '@/Utils/styleMeta.js';

const props = defineProps({
    authUser: {
        type: Object,
        default: null,
    },
    project: {
        type: Object,
        required: true,
    },
    video: {
        type: Object,
        required: true,
    },
    presentationModes: {
        type: Array,
        required: true,
    },
    visualStyles: {
        type: Array,
        required: true,
    },
    languages: {
        type: Array,
        required: true,
    },
    videoModelOptions: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();

const route = createRouteResolver(page.props.routes);

const form = useForm({
    title: props.video.title,
    target_duration_seconds: props.video.target_duration_seconds,
    presentation_mode_override: props.video.presentation_mode_override ?? '',
    visual_style_override: props.video.visual_style_override ?? '',
    language_override: props.video.language_override ?? '',
    animation: props.video.settings?.animation?.enabled === undefined
        ? ''
        : (props.video.settings.animation.enabled ? '1' : '0'),
    generation_mode: props.video.generation_mode_override ?? '',
    video_model: props.video.video_model_override ?? '',
    video_resolution: props.video.video_resolution_override ?? '',
});

// Server-verified catalog (Replicate primary + Runway alternative) with
// per-model USD/s rates — the frontend never hardcodes models or rates.
const videoModels = props.videoModelOptions ?? [];

// The model in force: the override when set, else the effective default.
const selectedModel = computed(() => videoModels.find(
    (model) => model.value === (form.video_model === '' ? props.video.video_model : form.video_model),
) ?? null);

// Resolution tiers of the selected model (empty for single-rate models).
const resolutionOptions = computed(() => {
    const tiers = selectedModel.value?.resolutions;

    if (!tiers) {
        return [];
    }

    return Object.entries(tiers).map(([value, rate]) => ({ value, rate }));
});

const defaultResolution = computed(() => selectedModel.value?.default_resolution ?? '');

// Switching models may invalidate the stored tier — fall back to the new
// model's default instead of submitting a rejected pair.
watch(() => form.video_model, () => {
    if (form.video_resolution !== ''
        && !resolutionOptions.value.some((tier) => tier.value === form.video_resolution)) {
        form.video_resolution = '';
    }
});

const STEPS = [
    { id: 'basics', label: 'Basics', index: 1 },
    { id: 'style', label: 'Visual style', index: 2 },
    { id: 'language', label: 'Language', index: 3 },
    { id: 'audio', label: 'Audio workflow', index: 4 },
    { id: 'generation', label: 'AI animation', index: 5 },
    { id: 'review', label: 'Review', index: 6 },
];

const currentStep = ref(1);

function goToStep(index) {
    currentStep.value = index;
}

function nextStep() {
    currentStep.value = Math.min(currentStep.value + 1, STEPS.length);
}

function previousStep() {
    currentStep.value = Math.max(currentStep.value - 1, 1);
}

const selectedStyle = computed(() => props.visualStyles.find((style) => style.value === form.visual_style_override) ?? null);

const selectedLanguage = computed(() => props.languages.find((language) => language.value === form.language_override) ?? null);

const selectedMode = computed(() => props.presentationModes.find((mode) => mode.value === form.presentation_mode_override) ?? null);

const settingsError = computed(() => form.errors.settings ?? '');

function submit() {
    const baseSettings = { ...(props.video.settings ?? {}) };

    // Animation: '' inherits (remove the key), '1'/'0' is an explicit
    // per-video override. Narrator voice config is preserved untouched.
    if (form.animation === '') {
        delete baseSettings.animation;
    } else {
        baseSettings.animation = { enabled: form.animation === '1' };
    }

    if (form.generation_mode === '') {
        delete baseSettings.generation_mode;
    } else {
        baseSettings.generation_mode = form.generation_mode;
    }

    if (form.video_model === '') {
        delete baseSettings.video_model;
    } else {
        baseSettings.video_model = form.video_model;
    }

    if (form.video_resolution === '') {
        delete baseSettings.video_resolution;
    } else {
        baseSettings.video_resolution = form.video_resolution;
    }

    form
        .transform((data) => ({
            title: data.title,
            target_duration_seconds: data.target_duration_seconds,
            presentation_mode_override: data.presentation_mode_override || null,
            visual_style_override: data.visual_style_override || null,
            language_override: data.language_override || null,
            settings: baseSettings,
        }))
        .patch(route('videos.update', [props.project.id, props.video.id]), {
            preserveScroll: true,
        });
}

// "Reset to project default" is the same as clearing the override — the
// backend stores NULL and the effective value falls back to the project.
function resetOverrides() {
    form.presentation_mode_override = '';
    form.visual_style_override = '';
    form.language_override = '';
}
</script>

<template>
    <AppLayout
        :auth-user="authUser"
        :project="project"
    >
        <p class="text-sm text-gray-500">
            Project {{ project.title }}
        </p>
        <h1 class="text-2xl font-semibold text-gray-900">
            Video settings — {{ video.title }}
        </h1>
        <p class="mt-1 max-w-2xl text-sm text-gray-600">
            Walk through the same guided steps as creation. Settings left on “project default”
            inherit ({{ project.visual_style }}, {{ project.language }}) — the current effective
            values are shown on each card.
        </p>

        <ConfigStepper
            class="mt-6"
            :steps="STEPS"
            :current="currentStep"
            @navigate="goToStep"
        />

        <form
            class="mt-6 max-w-4xl space-y-6 rounded-xl border border-gray-200 bg-white p-6 shadow-xs"
            @submit.prevent="submit"
        >
            <!-- Step 1 — Basics -->
            <section v-show="currentStep === 1">
                <h2 class="text-lg font-semibold text-gray-900">
                    Name and length
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    The story generator plans scenes to the AI model's clip length so each animation
                    plays through (about one scene per 6 seconds with the default model) — the target
                    duration steers pacing more than anything else.
                </p>
                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <TextInput
                        id="title"
                        v-model="form.title"
                        type="text"
                        label="Title"
                        required
                        maxlength="255"
                        :error="form.errors.title"
                    />
                    <TextInput
                        id="target_duration_seconds"
                        v-model.number="form.target_duration_seconds"
                        type="number"
                        label="Target duration (seconds)"
                        required
                        min="30"
                        max="90"
                        description="30–90 seconds. Scene durations add up to this target."
                        :error="form.errors.target_duration_seconds"
                    />
                </div>
            </section>

            <!-- Step 2 — Visual style -->
            <section v-show="currentStep === 2">
                <h2 class="text-lg font-semibold text-gray-900">
                    Pick the look of every scene
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    Each style sends different art direction to the scene-image and video prompts.
                    The current effective style for this video is
                    <span class="font-medium text-gray-900">{{ video.effective_visual_style }}</span>.
                </p>
                <div
                    class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
                    role="radiogroup"
                    aria-label="Visual style"
                >
                    <OptionCard
                        :selected="form.visual_style_override === ''"
                        badge="default"
                        @select="form.visual_style_override = ''"
                    >
                        <template #preview>
                            <div class="flex h-24 w-full items-center justify-center rounded-lg border border-dashed border-gray-300 bg-gray-50 text-gray-400">
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke-width="1.5"
                                    stroke="currentColor"
                                    class="h-8 w-8"
                                    aria-hidden="true"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M2.25 12.76c0 1.6 1.123 2.994 2.707 3.227 1.087.16 2.185.283 3.293.369V21l4.076-4.076a1.526 1.526 0 0 1 1.243-.42 48.5 48.5 0 0 0 8.93-2.275c1.733-.64 2.701-1.988 2.701-3.468 0-1.48-.968-2.828-2.701-3.468a48.5 48.5 0 0 0-8.93-2.275 1.526 1.526 0 0 1-1.243-.42L11.25 3V6.08a48.7 48.7 0 0 0-3.293.37c-1.584.233-2.707 1.626-2.707 3.228v5.082Z"
                                    />
                                </svg>
                            </div>
                        </template>
                        <template #title>
                            Project default ({{ project.visual_style }})
                        </template>
                        <template #description>
                            Inherit the style chosen for the whole project.
                        </template>
                    </OptionCard>
                    <OptionCard
                        v-for="style in visualStyles"
                        :key="style.value"
                        :selected="form.visual_style_override === style.value"
                        :badge="style.value === video.effective_visual_style ? 'current' : ''"
                        @select="form.visual_style_override = style.value"
                    >
                        <template #preview>
                            <VisualStyleSwatch
                                :value="style.value"
                                :label="style.label"
                            />
                        </template>
                        <template #title>
                            {{ style.label }}
                        </template>
                        <template #description>
                            {{ visualStyleDescription(style.value) }}
                        </template>
                    </OptionCard>
                </div>
                <p
                    v-if="form.errors.visual_style_override"
                    class="mt-2 text-sm text-red-600"
                >
                    {{ form.errors.visual_style_override }}
                </p>
                <button
                    type="button"
                    class="mt-3 text-sm font-medium text-indigo-600 hover:text-indigo-500"
                    @click="resetOverrides"
                >
                    Reset overrides to project defaults
                </button>
            </section>

            <!-- Step 3 — Language -->
            <section v-show="currentStep === 3">
                <h2 class="text-lg font-semibold text-gray-900">
                    Choose the story language
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    The story, narration and dialogue are written and spoken in this language.
                    Currently effective: <span class="font-medium text-gray-900">{{ video.effective_language }}</span>.
                </p>
                <div
                    class="mt-4 grid gap-2 sm:grid-cols-3 xl:grid-cols-4"
                    role="radiogroup"
                    aria-label="Language"
                >
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="form.language_override === '' ? 'true' : 'false'"
                        class="rounded-xl border px-3 py-2.5 text-left text-sm font-medium transition focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                        :class="form.language_override === ''
                            ? 'border-indigo-500 bg-indigo-50/40 ring-2 ring-indigo-500/30 text-indigo-900'
                            : 'border-gray-200 bg-white text-gray-700 hover:border-indigo-300 hover:bg-gray-50'"
                        @click="form.language_override = ''"
                    >
                        <span class="flex items-center justify-between gap-2">
                            Project default
                            <span class="text-xs font-normal text-gray-500">{{ project.language }}</span>
                        </span>
                    </button>
                    <button
                        v-for="language in languages"
                        :key="language.value"
                        type="button"
                        role="radio"
                        :aria-checked="form.language_override === language.value ? 'true' : 'false'"
                        class="rounded-xl border px-3 py-2.5 text-left text-sm font-medium transition focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                        :class="form.language_override === language.value
                            ? 'border-indigo-500 bg-indigo-50/40 ring-2 ring-indigo-500/30 text-indigo-900'
                            : 'border-gray-200 bg-white text-gray-700 hover:border-indigo-300 hover:bg-gray-50'"
                        @click="form.language_override = language.value"
                    >
                        {{ language.label }}
                    </button>
                </div>
                <p
                    v-if="form.errors.language_override"
                    class="mt-2 text-sm text-red-600"
                >
                    {{ form.errors.language_override }}
                </p>
            </section>

            <!-- Step 4 — Audio workflow -->
            <section v-show="currentStep === 4">
                <h2 class="text-lg font-semibold text-gray-900">
                    Decide how the story is heard
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    Currently effective: <span class="font-medium text-gray-900">{{ video.effective_presentation_mode.replaceAll('_', ' ') }}</span>.
                </p>
                <div
                    class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
                    role="radiogroup"
                    aria-label="Audio workflow"
                >
                    <OptionCard
                        :selected="form.presentation_mode_override === ''"
                        badge="default"
                        @select="form.presentation_mode_override = ''"
                    >
                        <template #preview>
                            <div class="flex h-14 w-full items-center justify-center rounded-lg border border-dashed border-gray-300 bg-gray-50 text-gray-400">
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke-width="1.5"
                                    stroke="currentColor"
                                    class="h-7 w-7"
                                    aria-hidden="true"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M9 9V4.5M9 9H3.75M9 9v6m0 0v4.5M9 15h5.25m5.25-3H21m-3.75 0V6.75m0 9V15m0 0h3.75"
                                    />
                                </svg>
                            </div>
                        </template>
                        <template #title>
                            Project default ({{ project.presentation_mode.replaceAll('_', ' ') }})
                        </template>
                        <template #description>
                            Inherit the project's audio workflow.
                        </template>
                    </OptionCard>
                    <OptionCard
                        v-for="mode in presentationModes"
                        :key="mode.value"
                        :selected="form.presentation_mode_override === mode.value"
                        :badge="mode.value === video.effective_presentation_mode ? 'current' : ''"
                        @select="form.presentation_mode_override = mode.value"
                    >
                        <template #preview>
                            <div class="flex h-14 w-full items-center justify-center rounded-lg bg-gradient-to-br from-indigo-50 to-purple-50 text-indigo-500">
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke-width="1.5"
                                    stroke="currentColor"
                                    class="h-7 w-7"
                                    aria-hidden="true"
                                >
                                    <path
                                        v-if="mode.value === 'narrator'"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M19.114 5.636a9 9 0 0 1 0 12.728M16.463 8.288a5.25 5.25 0 0 1 0 7.424M6.75 8.25l4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z"
                                    />
                                    <path
                                        v-else-if="mode.value === 'dialogue'"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M20.25 8.511c.884.284 1.5 1.128 1.5 2.097v4.286c0 1.136-.847 2.1-1.98 2.193-.34.027-.68.052-1.02.072v3.091l-3-3c-1.354 0-2.694-.055-4.02-.163a2.115 2.115 0 0 1-.825-.242m9.345-8.334a2.126 2.126 0 0 0-.476-.095 48.64 48.64 0 0 0-8.048 0c-1.131.094-1.976 1.057-1.976 2.192v4.286c0 .837.46 1.58 1.155 1.951m9.345-8.334V6.637c0-1.621-1.152-3.026-2.76-3.235A48.455 48.455 0 0 0 11.25 3c-2.115 0-4.198.137-6.24.402-1.608.209-2.76 1.614-2.76 3.235v6.226c0 1.621 1.152 3.026 2.76 3.235.577.075 1.157.14 1.74.194V21l4.155-4.155"
                                    />
                                    <path
                                        v-else-if="mode.value === 'silent'"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M17.25 9.75 19.5 12m0 0 2.25 2.25M19.5 12l2.25-2.25M19.5 12l-2.25 2.25m-10.5-6 4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z"
                                    />
                                    <path
                                        v-else-if="mode.value === 'speech_bubbles'"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M2.25 12.76c0 1.6 1.123 2.994 2.707 3.227 1.087.16 2.185.283 3.293.369V21l4.076-4.076a1.526 1.526 0 0 1 1.243-.42 48.5 48.5 0 0 0 8.93-2.275c1.733-.64 2.701-1.988 2.701-3.468 0-1.48-.968-2.828-2.701-3.468a48.5 48.5 0 0 0-8.93-2.275 1.526 1.526 0 0 1-1.243-.42L11.25 3V6.08a48.7 48.7 0 0 0-3.293.37c-1.584.233-2.707 1.626-2.707 3.228v5.082Z"
                                    />
                                    <path
                                        v-else
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="M6.429 9.75 15 4.5m-8.571 5.25a24.24 24.24 0 0 1 5.454-1.31m-5.454 1.31a24.219 24.219 0 0 0-1.72 4.844m7.174-6.154a24.302 24.302 0 0 1 4.792 1.222M12 20.25a24.15 24.15 0 0 0 3.546-.682m6.154-5.311a24.24 24.24 0 0 0-1.72-4.844m1.157 6.467a24.165 24.165 0 0 1-1.72 4.843M3.75 20.25a24.067 24.067 0 0 1 1.157-6.467m15.44 1.134a24.24 24.24 0 0 1-1.157 6.467m6.528 2.062"
                                    />
                                </svg>
                            </div>
                        </template>
                        <template #title>
                            {{ mode.label }}
                        </template>
                        <template #description>
                            {{ presentationModeDescription(mode.value) }}
                        </template>
                    </OptionCard>
                </div>
                <p
                    v-if="form.errors.presentation_mode_override"
                    class="mt-2 text-sm text-red-600"
                >
                    {{ form.errors.presentation_mode_override }}
                </p>
            </section>

            <!-- Step 5 — AI animation -->
            <section v-show="currentStep === 5">
                <h2 class="text-lg font-semibold text-gray-900">
                    Still images or AI-animated clips?
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    AI animation generates a short image-to-video clip per scene (billed per second
                    of generated video — roughly $2.70–$10 per 60-second video depending on the model
                    and resolution tier). Still-image mode stays the low-cost default with FFmpeg motion.
                </p>

                <div
                    class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
                    role="radiogroup"
                    aria-label="Generation mode"
                >
                    <OptionCard
                        :selected="form.generation_mode === ''"
                        badge="default"
                        @select="form.generation_mode = ''"
                    >
                        <template #preview>
                            <div class="flex h-14 w-full items-center justify-center rounded-lg border border-dashed border-gray-300 bg-gray-50 text-gray-400 text-xs font-medium px-3 text-center">
                                {{ video.generation_mode === 'animated' ? 'Currently: AI animated' : 'Currently: still images' }}
                            </div>
                        </template>
                        <template #title>
                            Project default ({{ video.generation_mode === 'animated' ? 'AI animated video' : 'Still images' }})
                        </template>
                        <template #description>
                            Keep whatever the project-level default resolves to.
                        </template>
                    </OptionCard>
                    <OptionCard
                        :selected="form.generation_mode === 'still'"
                        @select="form.generation_mode = 'still'"
                    >
                        <template #preview>
                            <div class="flex h-14 w-full items-center justify-center rounded-lg bg-gradient-to-br from-sky-50 to-cyan-50 text-sky-600">
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke-width="1.5"
                                    stroke="currentColor"
                                    class="h-7 w-7"
                                    aria-hidden="true"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909M3.75 21h16.5A1.5 1.5 0 0 0 21.75 19.5V4.5A1.5 1.5 0 0 0 20.25 3H3.75A1.5 1.5 0 0 0 2.25 4.5v15A1.5 1.5 0 0 0 3.75 21Z"
                                    />
                                </svg>
                            </div>
                        </template>
                        <template #title>
                            Still images
                        </template>
                        <template #description>
                            One illustrated frame per scene with FFmpeg Ken Burns motion — cheapest.
                        </template>
                    </OptionCard>
                    <OptionCard
                        :selected="form.generation_mode === 'animated'"
                        @select="form.generation_mode = 'animated'"
                    >
                        <template #preview>
                            <div class="flex h-14 w-full items-center justify-center rounded-lg bg-gradient-to-br from-fuchsia-50 to-violet-50 text-fuchsia-600">
                                <svg
                                    xmlns="http://www.w3.org/2000/svg"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke-width="1.5"
                                    stroke="currentColor"
                                    class="h-7 w-7"
                                    aria-hidden="true"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        d="m15.75 10.5 4.72-4.72a.75.75 0 0 1 1.28.53v11.38a.75.75 0 0 1-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25h-9A2.25 2.25 0 0 0 2.25 7.5v9a2.25 2.25 0 0 0 2.25 2.25Z"
                                    />
                                </svg>
                            </div>
                        </template>
                        <template #title>
                            AI animated video
                        </template>
                        <template #description>
                            Image-to-video clips per scene; audio-capable models can lip-sync dialogue.
                        </template>
                    </OptionCard>
                </div>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <SelectInput
                        id="video_model"
                        v-model="form.video_model"
                        label="AI video model"
                    >
                        <option value="">
                            Project default ({{ video.video_model }})
                        </option>
                        <option
                            v-for="model in videoModels"
                            :key="model.value"
                            :value="model.value"
                        >
                            {{ model.label }} ({{ model.provider }}) — {{ model.usd_per_second ? `$${model.usd_per_second.toFixed(3)}/s` : 'rate unverified' }}
                        </option>
                    </SelectInput>
                    <SelectInput
                        v-if="resolutionOptions.length"
                        id="video_resolution"
                        v-model="form.video_resolution"
                        label="Clip resolution"
                        description="Higher tiers cost more per second; tiers below the 768p quality floor are never offered."
                    >
                        <option value="">
                            Model default ({{ defaultResolution }})
                        </option>
                        <option
                            v-for="tier in resolutionOptions"
                            :key="tier.value"
                            :value="tier.value"
                        >
                            {{ tier.value }} — ${{ tier.rate.toFixed(3) }}/s
                        </option>
                    </SelectInput>
                    <SelectInput
                        id="animation"
                        v-model="form.animation"
                        label="Scene animation motion"
                    >
                        <option value="">
                            Project default ({{ props.video.settings?.animation?.enabled === undefined ? 'enabled' : (props.video.settings?.animation?.enabled ? 'enabled' : 'disabled') }})
                        </option>
                        <option value="1">
                            Enabled — breathing zoom + emotion-driven camera motion
                        </option>
                        <option value="0">
                            Disabled — plain Ken Burns motion
                        </option>
                    </SelectInput>
                </div>
                <p
                    v-if="settingsError"
                    class="mt-2 text-sm text-red-600"
                >
                    {{ settingsError }}
                </p>
            </section>

            <!-- Step 6 — Review -->
            <section v-show="currentStep === 6">
                <h2 class="text-lg font-semibold text-gray-900">
                    Review the changes
                </h2>
                <dl class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Title</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">{{ form.title }}</dd>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Target duration</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">{{ form.target_duration_seconds }} seconds</dd>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Visual style</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">
                            {{ selectedStyle?.label ?? `Project default (${project.visual_style})` }}
                        </dd>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Language</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">
                            {{ selectedLanguage?.label ?? `Project default (${project.language})` }}
                        </dd>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Audio workflow</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">
                            {{ selectedMode?.label ?? `Project default (${project.presentation_mode.replaceAll('_', ' ')})` }}
                        </dd>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Generation</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">
                            {{ form.generation_mode === '' ? 'Project default' : (form.generation_mode === 'animated' ? 'AI animated video' : 'Still images') }}
                            <template v-if="form.video_model !== ''"> · model {{ selectedModel?.value ?? form.video_model }}</template>
                            <template v-if="form.video_resolution !== ''"> · {{ form.video_resolution }}</template>
                        </dd>
                    </div>
                </dl>
                <p
                    v-if="form.errors.title || form.errors.target_duration_seconds || settingsError"
                    class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"
                    role="alert"
                >
                    {{ form.errors.title || form.errors.target_duration_seconds || settingsError }}
                    <button
                        type="button"
                        class="ml-1 font-semibold underline"
                        @click="goToStep(1)"
                    >
                        Fix in Basics
                    </button>
                </p>
            </section>

            <div class="flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4">
                <BaseButton
                    v-if="currentStep > 1"
                    variant="secondary"
                    type="button"
                    @click="previousStep"
                >
                    Back
                </BaseButton>
                <BaseButton
                    v-if="currentStep < STEPS.length"
                    type="button"
                    @click="nextStep"
                >
                    Continue
                </BaseButton>
                <BaseButton
                    v-else
                    type="submit"
                    :disabled="form.processing"
                    data-testid="save-video-settings"
                >
                    {{ form.processing ? 'Saving…' : 'Save settings' }}
                </BaseButton>
                <Link
                    :href="route('videos.index', project.id)"
                    :class="buttonVariants({ variant: 'ghost' })"
                >
                    Back to videos
                </Link>
            </div>
        </form>
    </AppLayout>
</template>
