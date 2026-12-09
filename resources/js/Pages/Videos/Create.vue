<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import ConfigStepper from '@/Components/ConfigStepper.vue';
import OptionCard from '@/Components/OptionCard.vue';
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
});

const page = usePage();

const route = createRouteResolver(page.props.routes);

const form = useForm({
    title: '',
    target_duration_seconds: props.project.target_duration_seconds ?? 60,
    presentation_mode_override: '',
    visual_style_override: '',
    language_override: '',
});

const STEPS = [
    { id: 'basics', label: 'Basics', index: 1 },
    { id: 'style', label: 'Visual style', index: 2 },
    { id: 'language', label: 'Language', index: 3 },
    { id: 'audio', label: 'Audio workflow', index: 4 },
    { id: 'review', label: 'Review', index: 5 },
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

function submit() {
    // Empty selections mean "inherit the project default".
    form
        .transform((data) => ({
            ...data,
            presentation_mode_override: data.presentation_mode_override || null,
            visual_style_override: data.visual_style_override || null,
            language_override: data.language_override || null,
        }))
        .post(route('videos.store', props.project.id));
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
            New video
        </h1>
        <p class="mt-1 max-w-2xl text-sm text-gray-600">
            Configure the video in four guided steps — every choice shows a visual example before
            you commit. Settings left on “project default” inherit
            ({{ project.visual_style }}, {{ project.language }}).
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
                    Name the video and set its length
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    The story generator fits roughly one scene per 8 seconds, so the target duration
                    steers pacing more than anything else.
                </p>
                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <TextInput
                        id="title"
                        v-model="form.title"
                        type="text"
                        label="Title"
                        required
                        maxlength="255"
                        description="A working title — the generated story may refine it."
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
                    Each style sends different art direction to the scene-image and video prompts —
                    the animated previews below show the flavor of each. One style per video keeps
                    the artwork consistent.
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
                            Inherit the style chosen for the whole project — best when this video belongs to a series.
                        </template>
                    </OptionCard>
                    <OptionCard
                        v-for="style in visualStyles"
                        :key="style.value"
                        :selected="form.visual_style_override === style.value"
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
            </section>

            <!-- Step 3 — Language -->
            <section v-show="currentStep === 3">
                <h2 class="text-lg font-semibold text-gray-900">
                    Choose the story language
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    The story, narration and dialogue are written and spoken in this language.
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
                    The audio workflow tells the pipeline which scenes get narration, which get
                    character dialogue, and which stay visual-only.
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
                            Inherit the project's audio workflow — consistent across the whole series.
                        </template>
                    </OptionCard>
                    <OptionCard
                        v-for="mode in presentationModes"
                        :key="mode.value"
                        :selected="form.presentation_mode_override === mode.value"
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

            <!-- Step 5 — Review -->
            <section v-show="currentStep === 5">
                <h2 class="text-lg font-semibold text-gray-900">
                    Review the configuration
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    Everything stays editable later on the video settings page.
                </p>
                <dl class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Title</dt>
                        <dd class="mt-1 text-sm font-medium text-gray-900">{{ form.title === '' ? '—' : form.title }}</dd>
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
                </dl>
                <p
                    v-if="form.errors.title || form.errors.target_duration_seconds"
                    class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"
                    role="alert"
                >
                    {{ form.errors.title || form.errors.target_duration_seconds }}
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
                    data-testid="create-video"
                >
                    {{ form.processing ? 'Creating…' : 'Create video' }}
                </BaseButton>
                <Link
                    :href="route('videos.index', project.id)"
                    :class="buttonVariants({ variant: 'ghost' })"
                >
                    Cancel
                </Link>
            </div>
        </form>
    </AppLayout>
</template>
