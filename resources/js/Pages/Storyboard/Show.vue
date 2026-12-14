<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AddDialogueLine from '@/Components/AddDialogueLine.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import CollapsibleSection from '@/Components/CollapsibleSection.vue';
import JobReports from '@/Components/JobReports.vue';
import ProviderBadge from '@/Components/ProviderBadge.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import FieldError from '@/Components/Form/FieldError.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import TextArea from '@/Components/Form/TextArea.vue';
import TextInput from '@/Components/Form/TextInput.vue';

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
    scenes: {
        type: Array,
        default: () => [],
    },
    characters: {
        type: Array,
        default: () => [],
    },
    durationTotal: {
        type: Number,
        default: 0,
    },
    toleranceSeconds: {
        type: Number,
        default: 2,
    },
    generationProviders: {
        type: Object,
        default: () => ({}),
    },
    planJobs: {
        type: Array,
        default: () => [],
    },
    planJobActive: {
        type: Boolean,
        default: false,
    },
    pipelineJobs: {
        type: Array,
        default: () => [],
    },
    pipelineJobActive: {
        type: Boolean,
        default: false,
    },
    imageJobs: {
        type: Array,
        default: () => [],
    },
    imageJobActive: {
        type: Boolean,
        default: false,
    },
    videoJobs: {
        type: Array,
        default: () => [],
    },
    videoJobActive: {
        type: Boolean,
        default: false,
    },
    referenceJobs: {
        type: Array,
        default: () => [],
    },
    referenceJobActive: {
        type: Boolean,
        default: false,
    },
    voiceJobs: {
        type: Array,
        default: () => [],
    },
    voiceJobActive: {
        type: Boolean,
        default: false,
    },
    hasReadyStory: {
        type: Boolean,
        default: false,
    },
    videoModelRates: {
        type: Object,
        default: () => ({}),
    },
    fullVideoEstimate: {
        type: Object,
        default: null,
    },
});

const editingSceneId = ref(null);

const addSceneForm = useForm({
    duration_seconds: 10,
    background_description: '',
    image_prompt: '',
    narration_text: '',
});

const editSceneForm = useForm({
    duration_seconds: 10,
    background_description: '',
    image_prompt: '',
    narration_text: '',
    motion_action: '',
    motion_camera: '',
    motion_environment: '',
});

const editingLineId = ref(null);

const editLineForm = useForm({
    character_id: '',
    text: '',
    emotion: '',
    voice_instructions: '',
});

function startEditLine(line) {
    editingLineId.value = line.id;
    editLineForm.character_id = line.character_id ?? '';
    editLineForm.text = line.text;
    editLineForm.emotion = line.emotion ?? '';
    editLineForm.voice_instructions = line.voice_instructions ?? '';
}

function submitEditLine(scene) {
    // An empty select means "narrator" — the API expects null, not ''.
    editLineForm
        .transform((data) => ({
            ...data,
            character_id: data.character_id === '' ? null : data.character_id,
        }))
        .patch(route('dialogue-lines.update', [props.project.id, props.video.id, scene.id, editingLineId.value]), {
            onSuccess: () => {
                editingLineId.value = null;
            },
        });
}

const completeForm = useForm({});
const reorderForm = useForm({});
const planForm = useForm({});
const imageForm = useForm({});
const videoForm = useForm({});
const assignVoicesForm = useForm({});
const fullVideoForm = useForm({
    mode: 'animated',
});

// ONE shared per-scene animation form: its processing flag drives the
// button spinner, its error bag is rendered below (the previous anonymous
// useForm({}) swallowed every 422 error, which made the Animate button
// appear to do nothing).
const animateForm = useForm({});
const animatingSceneId = ref(null);

const latestPlanJob = computed(() => props.planJobs[0] ?? null);

// Which provider/model each pipeline stage uses — shown on every scene
// card (image generation) and the animate controls (video generation).
const imageProviderInfo = computed(() => props.generationProviders?.image ?? null);
const videoProviderInfo = computed(() => props.generationProviders?.video ?? null);

const anyJobActive = computed(() => props.planJobActive || props.imageJobActive || props.videoJobActive || props.referenceJobActive || props.voiceJobActive || props.pipelineJobActive);

// All background-job reports shown behind the Reports button: running jobs
// get a live count, failures a red count and safety-adjusted/duration
// warnings an amber count.
const storyboardJobs = computed(() => [
    ...props.pipelineJobs,
    ...props.planJobs,
    ...props.referenceJobs,
    ...props.imageJobs,
    ...props.videoJobs,
]);

const storyboardActiveCount = computed(
    () => storyboardJobs.value.filter((job) => ['queued', 'running'].includes(job.status)).length,
);

const storyboardErrorCount = computed(
    () => storyboardJobs.value.filter((job) => job.status === 'failed').length,
);

const storyboardWarningCount = computed(
    () => storyboardJobs.value.filter(
        (job) => job.status !== 'failed'
            && (job.result?.safety_recovery?.adjusted || job.result?.duration_warning),
    ).length,
);

const latestPipelineJob = computed(() => props.pipelineJobs[0] ?? null);

const fullVideoEstimateText = computed(() => {
    if (! props.fullVideoEstimate) {
        return '';
    }

    const parts = [];

    if (props.fullVideoEstimate.video > 0) {
        parts.push(`$${Number(props.fullVideoEstimate.video).toFixed(2)} video`);
    }

    if (props.fullVideoEstimate.voice > 0) {
        parts.push(`$${Number(props.fullVideoEstimate.voice).toFixed(2)} voice`);
    }

    if (parts.length === 0) {
        return 'no measurable provider cost for the selected configuration';
    }

    return `${parts.join(' + ')}${props.fullVideoEstimate.uncertain ? ' (voice/audio cost not precisely measurable for the configured provider)' : ''}`;
});

function generateFullVideo() {
    const estimate = fullVideoEstimateText.value;
    const modeLabel = fullVideoForm.mode === 'animated' ? 'AI animated video' : 'illustrated still video';

    const message = `Start the complete automated production now?\n\n`
        + `Mode: ${modeLabel}\n`
        + `Model: ${props.video.video_model}\n`
        + `Scenes: ${props.scenes.length || 'planned automatically from the story'}\n`
        + `Estimated provider cost: ${estimate}\n\n`
        + `One confirmation runs the whole pipeline: scene planning, references, scene images, ${fullVideoForm.mode === 'animated' ? 'AI animation, ' : ''}voices and final 9:16 assembly.`;

    if (! confirm(message)) {
        return;
    }

    fullVideoForm.post(route('storyboard.generate-full', [props.project.id, props.video.id]), {
        preserveScroll: true,
        onSuccess: () => startPolling(),
    });
}

const assignVoicesBusy = computed(() => assignVoicesForm.processing || props.voiceJobActive);

const animateError = computed(() => animateForm.errors.videos ?? '');

const animatedCostTotal = computed(() => {
    if (props.scenes.length === 0) {
        return null;
    }

    const rate = Number(props.videoModelRates[props.video.video_model] ?? 0);

    if (! rate) {
        return null;
    }

    const seconds = props.scenes.reduce((total, scene) => total + Math.ceil(scene.duration_seconds), 0);

    return `$${(rate * seconds).toFixed(2)}`;
});

function sceneCostEstimate(scene) {
    const rate = Number(props.videoModelRates[props.video.video_model] ?? 0);

    if (! rate) {
        return null;
    }

    return `$${(rate * Math.ceil(scene.duration_seconds)).toFixed(2)}`;
}

function voiceLabelFor(characterId) {
    if (! characterId) {
        return 'Narrator voice';
    }

    const character = props.characters.find((candidate) => candidate.id === characterId);

    if (! character?.voice_config?.voice) {
        return 'Default voice';
    }

    return String(character.voice_config.voice).replaceAll('_', ' ');
}

// Per-scene AI animation state derived from the video-scoped scene-video
// jobs: the newest job per scene decides, an active job always wins over a
// finished one (retry supersedes an older failure).
const sceneVideoStates = computed(() => {
    const latest = {};
    const active = {};

    for (const job of props.videoJobs) {
        const sceneId = job.payload?.scene_id;

        if (! sceneId) {
            continue;
        }

        if (latest[sceneId] === undefined) {
            latest[sceneId] = job;
        }

        if (['queued', 'running'].includes(job.status)) {
            if (active[sceneId] === undefined || job.id > active[sceneId].id) {
                active[sceneId] = job;
            }
        }
    }

    const map = {};

    for (const scene of props.scenes) {
        const job = active[scene.id] ?? latest[scene.id] ?? null;

        if (job === null) {
            map[scene.id] = { state: scene.has_clip ? 'completed' : 'not_generated', job: null };
        } else if (['queued', 'running'].includes(job.status)) {
            map[scene.id] = { state: job.status === 'running' ? 'processing' : 'queued', job };
        } else if (job.status === 'failed' || job.status === 'cancelled') {
            map[scene.id] = { state: 'failed', job };
        } else {
            map[scene.id] = { state: scene.has_clip ? 'completed' : 'not_generated', job };
        }
    }

    return map;
});

function sceneVideoState(scene) {
    return sceneVideoStates.value[scene.id]?.state ?? (scene.has_clip ? 'completed' : 'not_generated');
}

const STATE_BADGES = {
    not_generated: { label: 'Not generated', class: 'bg-gray-100 text-gray-600' },
    queued: { label: 'Queued', class: 'bg-indigo-50 text-indigo-700' },
    processing: { label: 'Animating…', class: 'bg-indigo-50 text-indigo-700' },
    completed: { label: 'AI clip ready', class: 'bg-emerald-50 text-emerald-700' },
    failed: { label: 'Failed', class: 'bg-red-50 text-red-700' },
};

function sceneStateBadge(scene) {
    return STATE_BADGES[sceneVideoState(scene)] ?? STATE_BADGES.not_generated;
}

const detailsOpen = ref({});
const imagePreviewOpen = ref({});

function detailsVisible(sceneId) {
    return detailsOpen.value[sceneId] ?? false;
}

function toggleDetails(sceneId) {
    detailsOpen.value[sceneId] = ! detailsVisible(sceneId);
}

function imagePreviewVisible(scene) {
    return imagePreviewOpen.value[scene.id] ?? scene.has_clip === false;
}

function toggleImagePreview(scene) {
    imagePreviewOpen.value[scene.id] = ! imagePreviewVisible(scene);
}

function submitAddScene() {
    addSceneForm.post(route('scenes.store', [props.project.id, props.video.id]), {
        onSuccess: () => addSceneForm.reset(),
    });
}

function startEdit(scene) {
    editingSceneId.value = scene.id;
    editSceneForm.duration_seconds = scene.duration_seconds;
    editSceneForm.background_description = scene.background_description;
    editSceneForm.image_prompt = scene.image_prompt;
    editSceneForm.narration_text = scene.narration_text ?? '';
    editSceneForm.motion_action = scene.motion_action ?? '';
    editSceneForm.motion_camera = scene.motion_camera ?? '';
    editSceneForm.motion_environment = scene.motion_environment ?? '';
}

function submitEditScene() {
    editSceneForm.patch(route('scenes.update', [props.project.id, props.video.id, editingSceneId.value]), {
        onSuccess: () => {
            editingSceneId.value = null;
        },
    });
}

function destroyScene(scene) {
    if (confirm(`Delete scene ${scene.number}?`)) {
        useForm({}).delete(route('scenes.destroy', [props.project.id, props.video.id, scene.id]));
    }
}

function destroyLine(scene, line) {
    useForm({}).delete(route('dialogue-lines.destroy', [props.project.id, props.video.id, scene.id, line.id]));
}

function moveScene(scene, direction) {
    const ids = props.scenes.map((s) => s.id);
    const index = ids.indexOf(scene.id);
    const target = index + direction;
    if (target < 0 || target >= ids.length) {
        return;
    }
    [ids[index], ids[target]] = [ids[target], ids[index]];
    // useForm ignores the visit "data" option — serialize via transform
    // (the empty form would otherwise post without scene_ids).
    reorderForm
        .transform(() => ({ scene_ids: ids }))
        .post(route('scenes.reorder', [props.project.id, props.video.id]));
}

function completeStoryboard() {
    completeForm.post(route('storyboard.complete', [props.project.id, props.video.id]));
}

function generatePlan() {
    planForm.post(route('storyboard.generate-plan', [props.project.id, props.video.id]), {
        onSuccess: () => startPolling(),
    });
}

function generateImages() {
    imageForm.post(route('storyboard.generate-images', [props.project.id, props.video.id]), {
        onSuccess: () => startPolling(),
    });
}

function generateVideos() {
    videoForm.post(route('storyboard.generate-videos', [props.project.id, props.video.id]), {
        preserveScroll: true,
        onSuccess: () => startPolling(),
    });
}

function assignVoices() {
    // The assignment runs synchronously and redirects back here — keep the
    // scroll position so the user does not lose their place in the scenes.
    assignVoicesForm.post(route('storyboard.assign-voices', [props.project.id, props.video.id]), {
        preserveScroll: true,
    });
}

function generateSceneImage(scene) {
    useForm({}).post(route('scenes.generate-image', [props.project.id, props.video.id, scene.id]), {
        onSuccess: () => startPolling(),
    });
}

// Safety Prompt Recovery: one shared prompt form for the scene whose recovery
// panel is open (adjusted-prompt inspection, manual edit and retry).
const recoveryTargetId = ref(null);
const recoveryForm = useForm({
    image_prompt: '',
});

function recoveryPanelVisible(scene) {
    return recoveryTargetId.value === `scene-${scene.id}`;
}

function toggleRecoveryPanel(scene, prefillPrompt) {
    if (recoveryPanelVisible(scene)) {
        recoveryTargetId.value = null;
        return;
    }

    recoveryTargetId.value = `scene-${scene.id}`;
    recoveryForm.image_prompt = prefillPrompt ?? scene.adjusted_image_prompt ?? scene.image_prompt;
}

// Latest failed scene-image job with recorded safety recovery for this scene.
function sceneRecoveryFailure(scene) {
    if (scene.status !== 'failed') {
        return null;
    }

    const job = props.imageJobs.find(
        (candidate) => candidate.payload?.scene_id === scene.id
            && candidate.status === 'failed'
            && candidate.result?.safety_recovery,
    );

    return job ? { job, recovery: job.result.safety_recovery } : null;
}

function regenerateSceneImage(scene) {
    recoveryForm
        .transform((data) => ({
            image_prompt: data.image_prompt === '' ? null : data.image_prompt,
        }))
        .post(route('scenes.generate-image', [props.project.id, props.video.id, scene.id]), {
            preserveScroll: true,
            onSuccess: () => {
                recoveryTargetId.value = null;
                startPolling();
            },
        });
}

function generateSceneVideo(scene) {
    animatingSceneId.value = scene.id;

    animateForm
        .transform((data) => ({ ...data }))
        .post(route('scenes.generate-video', [props.project.id, props.video.id, scene.id]), {
            preserveScroll: true,
            onSuccess: () => startPolling(),
            onFinish: () => {
                animatingSceneId.value = null;
            },
        });
}

const pollTimer = ref(null);

function startPolling() {
    if (pollTimer.value !== null) {
        return;
    }

    pollTimer.value = setInterval(() => {
        router.reload({
            only: ['planJobs', 'planJobActive', 'pipelineJobs', 'pipelineJobActive', 'imageJobs', 'imageJobActive', 'videoJobs', 'videoJobActive', 'referenceJobs', 'referenceJobActive', 'voiceJobs', 'voiceJobActive', 'scenes', 'characters', 'durationTotal'],
        });
    }, 3000);
}

function stopPolling() {
    if (pollTimer.value !== null) {
        clearInterval(pollTimer.value);
        pollTimer.value = null;
    }
}

watch(
    anyJobActive,
    (active) => {
        if (!active) {
            stopPolling();
        }
    },
);

onBeforeUnmount(stopPolling);

if (anyJobActive.value) {
    startPolling();
}
</script>

<template>
    <AppLayout
        :auth-user="authUser"
        :project="project"
        :video="video"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold text-gray-900">Storyboard</h1>
                <p class="mt-1 text-sm text-gray-600">
                    {{ project.title }} · {{ video.title }} — target {{ video.target_duration_seconds }} s, current total
                    {{ Number(durationTotal).toFixed(2) }} s (± {{ toleranceSeconds }} s tolerance)
                </p>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-3">
                <Link
                    :href="route('story.edit', [project.id, video.id])"
                    class="text-sm text-indigo-600 hover:text-indigo-800"
                >
                    Story editor
                </Link>
                <Link
                    :href="route('render.show', [project.id, video.id])"
                    class="text-sm text-indigo-600 hover:text-indigo-800"
                >
                    Render
                </Link>
                <BaseButton
                    variant="outline"
                    :disabled="planForm.processing || planJobActive || !hasReadyStory"
                    :title="hasReadyStory ? '' : 'Generate or save a ready story first'"
                    @click="generatePlan"
                >
                    {{ planJobActive ? 'Planning…' : 'Generate scene plan with AI' }}
                </BaseButton>
                <BaseButton
                    variant="outline"
                    :disabled="imageForm.processing || imageJobActive || referenceJobActive || scenes.length === 0"
                    :title="scenes.length === 0 ? 'Generate or add a scene plan first' : ''"
                    @click="generateImages"
                >
                    {{ imageJobActive || referenceJobActive ? 'Generating images…' : 'Generate scene images' }}
                </BaseButton>
                <BaseButton
                    variant="outline"
                    :disabled="videoForm.processing || videoJobActive || video.generation_mode !== 'animated' || scenes.length === 0"
                    :title="video.generation_mode !== 'animated' ? 'Switch the generation mode to AI animated video in the video settings' : (scenes.length === 0 ? 'Generate or add a scene plan first' : '')"
                    @click="generateVideos"
                >
                    {{ videoJobActive ? 'Animating…' : 'Animate scenes with AI' }}
                </BaseButton>
                <BaseButton
                    :disabled="completeForm.processing"
                    @click="completeStoryboard"
                >
                    Complete storyboard
                </BaseButton>
            </div>
        </div>

        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-500">
            <p v-if="animatedCostTotal && video.generation_mode === 'animated'">
                Estimated cost to animate all {{ scenes.length }} scene(s): {{ animatedCostTotal }} (model {{ video.video_model }})
            </p>
            <p class="flex items-center gap-2">
                Scene planning text:
                <ProviderBadge :info="generationProviders?.text ?? null" />
                · Scene images:
                <ProviderBadge :info="generationProviders?.image ?? null" />
                · Scene video:
                <ProviderBadge :info="generationProviders?.video ?? null" />
            </p>
        </div>

        <div class="mt-4 flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
            <div class="flex flex-wrap items-center gap-3">
                <BaseButton
                    variant="secondary"
                    :disabled="assignVoicesBusy"
                    @click="assignVoices"
                >
                    <span
                        v-if="assignVoicesBusy"
                        class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-gray-300 border-t-gray-600"
                        aria-hidden="true"
                    />
                    {{ assignVoicesBusy ? 'Assigning voices…' : 'Assign voices with AI' }}
                </BaseButton>
                <p class="text-sm text-gray-500">
                    Let the AI pick speaker, emotion and delivery for dialogue lines missing them.
                </p>
            </div>
            <JobReports
                v-if="storyboardJobs.length > 0"
                title="Generation reports"
                align="end"
                :active-count="storyboardActiveCount"
                :error-count="storyboardErrorCount"
                :warning-count="storyboardWarningCount"
            >
                <div class="space-y-6">
                    <section
                        v-if="pipelineJobs.length > 0"
                        class="space-y-3"
                    >
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Full-video pipeline
                        </h3>
                        <div
                            v-for="job in pipelineJobs"
                            :key="`pipeline-${job.id}`"
                            class="rounded-md border p-3 text-sm"
                            :class="{
                                'border-gray-200 bg-gray-50 text-gray-700': ['succeeded', 'cancelled'].includes(job.status),
                                'border-indigo-300 bg-white text-indigo-800': ['queued', 'running'].includes(job.status),
                                'border-red-200 bg-red-50 text-red-700': job.status === 'failed',
                            }"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <span class="font-medium">
                                    Full-video pipeline #{{ job.id }} — {{ job.status.replaceAll('_', ' ') }}
                                    <template v-if="['queued', 'running'].includes(job.status) && job.payload?.stage">
                                        · stage: {{ job.payload.stage }}
                                    </template>
                                    <template v-if="job.result?.mode">
                                        · {{ job.result.mode }} mode · {{ job.result.scenes }} scene(s)
                                    </template>
                                </span>
                                <span class="text-xs text-gray-500">
                                    attempt {{ job.attempts }}/{{ job.max_attempts }}
                                </span>
                            </div>
                            <div
                                v-if="['queued', 'running'].includes(job.status)"
                                class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-indigo-100"
                            >
                                <div
                                    class="h-full rounded-full bg-indigo-600 transition-all"
                                    :style="{ width: `${Math.max(2, job.progress)}%` }"
                                />
                            </div>
                            <p
                                v-if="job.error_message"
                                class="mt-1"
                            >
                                {{ job.error_message }}
                            </p>
                            <p
                                v-else-if="job.status === 'succeeded'"
                                class="mt-1"
                            >
                                Video assembled — open the Render page to preview and download the final MP4.
                            </p>
                        </div>
                    </section>

                    <section
                        v-if="planJobs.length > 0"
                        class="space-y-3"
                    >
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                            AI scene plans
                        </h3>
                        <div
                            v-for="job in planJobs"
                            :key="job.id"
                            class="rounded-md border p-3 text-sm"
                            :class="{
                                'border-gray-200 bg-gray-50 text-gray-700': ['succeeded', 'cancelled'].includes(job.status),
                                'border-indigo-200 bg-indigo-50 text-indigo-700': ['queued', 'running'].includes(job.status),
                                'border-red-200 bg-red-50 text-red-700': job.status === 'failed',
                            }"
                        >
                            <div class="flex items-center justify-between gap-3">
                                <span class="font-medium capitalize">
                                    AI scene plan #{{ job.id }} — {{ job.status.replaceAll('_', ' ') }}
                                </span>
                                <span class="text-xs text-gray-500">
                                    attempt {{ job.attempts }}/{{ job.max_attempts }}
                                </span>
                            </div>
                            <p
                                v-if="job.error_message"
                                class="mt-1"
                            >
                                {{ job.error_message }}
                            </p>
                            <p
                                v-else-if="job.status === 'succeeded' && job.result"
                                class="mt-1"
                            >
                                Planned {{ job.result.scenes }} scenes ({{ job.result.characters }} characters), total
                                {{ job.result.duration_total }} s — edit anything below, then complete the storyboard.
                            </p>
                            <p
                                v-if="job.status === 'succeeded' && job.result?.duration_warning"
                                class="mt-1 text-amber-700"
                            >
                                {{ job.result.duration_warning }}
                            </p>
                        </div>
                    </section>

                    <section
                        v-if="referenceJobs.length > 0"
                        class="space-y-3"
                    >
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Character references
                        </h3>
                        <div
                            v-for="job in referenceJobs"
                            :key="`reference-${job.id}`"
                            class="rounded-md border p-3 text-sm"
                            :class="{
                                'border-gray-200 bg-gray-50 text-gray-700': ['succeeded', 'cancelled'].includes(job.status),
                                'border-indigo-200 bg-indigo-50 text-indigo-700': ['queued', 'running'].includes(job.status),
                                'border-red-200 bg-red-50 text-red-700': job.status === 'failed',
                            }"
                        >
                            <div class="flex items-center justify-between gap-3">
                                <span class="font-medium capitalize">
                                    Character reference #{{ job.id }}<template v-if="job.payload?.character_name"> — {{ job.payload.character_name }}</template> — {{ job.status.replaceAll('_', ' ') }}
                                </span>
                                <span class="text-xs text-gray-500">
                                    attempt {{ job.attempts }}/{{ job.max_attempts }}
                                </span>
                            </div>
                            <p
                                v-if="job.error_message"
                                class="mt-1"
                            >
                                {{ job.error_message }}
                            </p>
                        </div>
                    </section>

                    <section
                        v-if="imageJobs.length > 0"
                        class="space-y-3"
                    >
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Scene images
                        </h3>
                        <div
                            v-for="job in imageJobs"
                            :key="`image-${job.id}`"
                            class="rounded-md border p-3 text-sm"
                            :class="{
                                'border-gray-200 bg-gray-50 text-gray-700': ['succeeded', 'cancelled'].includes(job.status),
                                'border-indigo-200 bg-indigo-50 text-indigo-700': ['queued', 'running'].includes(job.status),
                                'border-red-200 bg-red-50 text-red-700': job.status === 'failed',
                            }"
                        >
                            <div class="flex items-center justify-between gap-3">
                                <span class="font-medium capitalize">
                                    Scene image #{{ job.id }}<template v-if="job.payload?.scene_number"> — scene {{ job.payload.scene_number }}</template> — {{ job.status.replaceAll('_', ' ') }}
                                </span>
                                <span class="text-xs text-gray-500">
                                    attempt {{ job.attempts }}/{{ job.max_attempts }}
                                </span>
                            </div>
                            <p
                                v-if="job.error_message"
                                class="mt-1"
                            >
                                {{ job.error_message }}
                            </p>
                        </div>
                    </section>

                    <section
                        v-if="videoJobs.length > 0"
                        class="space-y-3"
                    >
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                            AI animation
                        </h3>
                        <div
                            v-for="job in videoJobs"
                            :key="`video-${job.id}`"
                            class="rounded-md border p-3 text-sm"
                            :class="{
                                'border-gray-200 bg-gray-50 text-gray-700': ['succeeded', 'cancelled'].includes(job.status),
                                'border-indigo-200 bg-indigo-50 text-indigo-700': ['queued', 'running'].includes(job.status),
                                'border-red-200 bg-red-50 text-red-700': job.status === 'failed',
                            }"
                        >
                            <div class="flex items-center justify-between gap-3">
                                <span class="font-medium capitalize">
                                    AI animation #{{ job.id }}<template v-if="job.payload?.scene_number"> — scene {{ job.payload.scene_number }}</template> — {{ job.status.replaceAll('_', ' ') }}
                                </span>
                                <span class="text-xs text-gray-500">
                                    attempt {{ job.attempts }}/{{ job.max_attempts }}
                                </span>
                            </div>
                            <p
                                v-if="job.error_message"
                                class="mt-1"
                            >
                                {{ job.error_message }}
                            </p>
                        </div>
                    </section>
                </div>
            </JobReports>
        </div>

        <section class="mt-4 rounded-xl border-2 border-indigo-200 bg-indigo-50/60 p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0">
                    <h2 class="text-base font-semibold text-indigo-900">
                        Generate video — one click, fully automated
                    </h2>
                    <p class="mt-1 text-sm text-indigo-800">
                        Runs the complete production from the ready story: scene planning, character references, scene images,
                        <template v-if="fullVideoForm.mode === 'animated'">AI animation ({{ video.video_model }}),</template>
                        voices and the final 9:16 assembly — no per-scene approvals.
                    </p>
                    <p class="mt-1 text-sm font-medium text-indigo-900">
                        Estimated provider cost: {{ fullVideoEstimateText }}
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <span
                        id="fullvideo-mode-label"
                        class="text-sm font-medium text-indigo-900"
                    >Mode</span>
                    <SelectInput
                        v-model="fullVideoForm.mode"
                        aria-labelledby="fullvideo-mode-label"
                        class="w-56"
                        :disabled="pipelineJobActive"
                    >
                        <option value="animated">
                            AI animated
                        </option>
                        <option value="still">
                            Illustrated (still images)
                        </option>
                    </SelectInput>
                    <BaseButton
                        :disabled="pipelineJobActive || !hasReadyStory || fullVideoForm.processing"
                        :title="hasReadyStory ? '' : 'Generate or save a ready story first'"
                        @click="generateFullVideo"
                    >
                        <span
                            v-if="pipelineJobActive"
                            class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-white/40 border-t-white"
                            aria-hidden="true"
                        />
                        {{ pipelineJobActive ? 'Pipeline running…' : (fullVideoForm.processing ? 'Starting…' : 'Generate Video') }}
                    </BaseButton>
                </div>
            </div>
            <p
                v-if="video.generation_mode !== 'animated'"
                class="mt-3 text-sm font-medium text-amber-700"
            >
                Switch the generation mode to AI animated video in the video settings
            </p>
            <p
                v-if="fullVideoForm.errors.full"
                class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700"
            >
                {{ fullVideoForm.errors.full }}
            </p>
        </section>

        <p
            v-if="planForm.errors.plan || imageForm.errors.images || videoForm.errors.videos || assignVoicesForm.errors.voices"
            class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700"
        >
            {{ planForm.errors.plan || imageForm.errors.images || videoForm.errors.videos || assignVoicesForm.errors.voices }}
        </p>

        <p
            v-if="animateError"
            class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700"
        >
            {{ animateError }}
        </p>

        <p
            v-if="completeForm.errors.duration_sum || completeForm.errors.status"
            class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700"
        >
            {{ completeForm.errors.duration_sum || completeForm.errors.status }}
        </p>

        <p
            v-if="reorderForm.errors.scene_ids"
            class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700"
        >
            {{ reorderForm.errors.scene_ids }}
        </p>

        <div class="mt-6 grid items-start gap-4 lg:grid-cols-2 2xl:grid-cols-3">
            <p
                v-if="scenes.length === 0"
                class="rounded-lg border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-600 lg:col-span-2 2xl:col-span-3"
            >
                No scenes yet. Add your first scene below.
            </p>

            <article
                v-for="scene in scenes"
                :key="scene.id"
                class="flex flex-col rounded-xl border border-gray-200 bg-white shadow-sm"
            >
                <header class="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-700">
                            Scene {{ scene.number }}
                        </span>
                        <span class="text-xs text-gray-500">{{ scene.duration_seconds }} s</span>
                        <ProviderBadge :info="imageProviderInfo" label="image generation" />
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="sceneStateBadge(scene).class"
                        >
                            <span
                                v-if="['queued', 'processing'].includes(sceneVideoState(scene))"
                                class="mr-1 h-2 w-2 animate-spin rounded-full border border-indigo-300 border-t-indigo-600"
                                aria-hidden="true"
                            />
                            {{ sceneStateBadge(scene).label }}
                        </span>
                        <span
                            v-if="scene.image_prompt_adjusted"
                            class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700"
                            title="The prompt was rejected by the provider's safety system and automatically adjusted"
                        >
                            Prompt adjusted for safety
                        </span>
                    </div>
                    <div class="flex gap-2 text-xs">
                        <button
                            type="button"
                            class="text-gray-400 hover:text-gray-700 disabled:opacity-30"
                            :disabled="index === 0 || reorderForm.processing"
                            :aria-label="`Move scene ${scene.number} up`"
                            @click="moveScene(scene, -1)"
                        >
                            ↑
                        </button>
                        <button
                            type="button"
                            class="text-gray-400 hover:text-gray-700 disabled:opacity-30"
                            :disabled="index === scenes.length - 1 || reorderForm.processing"
                            :aria-label="`Move scene ${scene.number} down`"
                            @click="moveScene(scene, 1)"
                        >
                            ↓
                        </button>
                        <button
                            type="button"
                            class="text-indigo-600 hover:text-indigo-800"
                            @click="editingSceneId === scene.id ? (editingSceneId = null) : startEdit(scene)"
                        >
                            {{ editingSceneId === scene.id ? 'Close' : 'Edit' }}
                        </button>
                        <button
                            type="button"
                            class="text-red-600 hover:text-red-800"
                            @click="destroyScene(scene)"
                        >
                            Delete
                        </button>
                    </div>
                </header>

                <div class="flex flex-1 flex-col gap-3 px-4 py-3">
                    <div class="flex gap-3">
                        <div class="flex w-28 shrink-0 flex-col gap-2">
                            <div class="flex aspect-[9/16] w-full items-center justify-center overflow-hidden rounded-md border border-gray-200 bg-gray-50">
                                <video
                                    v-if="scene.has_clip && sceneVideoState(scene) === 'completed'"
                                    :src="scene.clip_url"
                                    :poster="scene.image_url ?? undefined"
                                    controls
                                    preload="metadata"
                                    playsinline
                                    class="h-full w-full object-contain"
                                >
                                    Your browser cannot play this clip.
                                </video>
                                <img
                                    v-else-if="scene.image_url && imagePreviewVisible(scene)"
                                    :src="scene.image_url"
                                    :alt="`Scene ${scene.number} illustration`"
                                    class="h-full w-full object-cover"
                                >
                                <span
                                    v-else
                                    class="p-2 text-center text-xs text-gray-400"
                                >
                                    <template v-if="scene.status === 'image_generating' || sceneVideoState(scene) === 'processing'">
                                        Generating…
                                    </template>
                                    <template v-else>
                                        No image yet
                                    </template>
                                </span>
                            </div>
                            <button
                                v-if="scene.image_url"
                                type="button"
                                class="text-xs font-medium text-gray-500 hover:text-gray-800"
                                @click="toggleImagePreview(scene)"
                            >
                                {{ imagePreviewVisible(scene) ? 'Hide image' : 'Show image' }}
                            </button>
                            <button
                                type="button"
                                class="text-xs font-medium text-indigo-600 hover:text-indigo-800 disabled:opacity-40"
                                :disabled="imageForm.processing"
                                @click="generateSceneImage(scene)"
                            >
                                {{ scene.has_image ? 'Regenerate image' : 'Generate image' }}
                            </button>
                        </div>

                        <div class="min-w-0 flex-1 space-y-1.5 text-sm">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">
                                    Description
                                </p>
                                <p class="text-gray-700">
                                    {{ scene.background_description }}
                                </p>
                            </div>
                            <div v-if="scene.motion_action">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">
                                    Action
                                </p>
                                <p class="text-gray-700">
                                    {{ scene.motion_action }}
                                </p>
                            </div>
                            <div v-if="scene.motion_camera || scene.motion_environment">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">
                                    Camera / environment
                                </p>
                                <p class="text-gray-600">
                                    <template v-if="scene.motion_camera">{{ scene.motion_camera }}</template>
                                    <template v-if="scene.motion_camera && scene.motion_environment"> — </template>
                                    <template v-if="scene.motion_environment">{{ scene.motion_environment }}</template>
                                </p>
                            </div>
                            <div v-if="scene.narration_text">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">
                                    Narration
                                </p>
                                <p class="text-gray-700">
                                    {{ scene.narration_text }}
                                </p>
                            </div>
                            <p
                                v-if="sceneCostEstimate(scene) && video.generation_mode === 'animated'"
                                class="text-xs text-gray-500"
                            >
                                Animation estimate: {{ sceneCostEstimate(scene) }} ({{ video.video_model }})
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <BaseButton
                            v-if="sceneVideoState(scene) !== 'queued' && sceneVideoState(scene) !== 'processing'"
                            variant="outline"
                            class="!py-1.5 text-xs"
                            :disabled="animateForm.processing || video.generation_mode !== 'animated'"
                            :title="video.generation_mode !== 'animated' ? 'Switch the generation mode to AI animated video in the video settings' : ''"
                            @click="generateSceneVideo(scene)"
                        >
                            <span
                                v-if="animatingSceneId === scene.id && animateForm.processing"
                                class="h-3 w-3 animate-spin rounded-full border-2 border-gray-300 border-t-gray-600"
                                aria-hidden="true"
                            />
                            {{ animatingSceneId === scene.id && animateForm.processing
                                ? 'Queueing…'
                                : (sceneVideoState(scene) === 'failed'
                                    ? 'Retry animation'
                                    : (scene.has_clip ? 'Re-animate' : 'Animate')) }}
                        </BaseButton>
                        <span
                            v-if="scene.has_clip"
                            class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700"
                        >
                            {{ scene.clip_model ?? 'AI clip' }}
                        </span>
                        <button
                            type="button"
                            class="text-xs font-medium text-gray-500 hover:text-gray-800"
                            @click="toggleDetails(scene.id)"
                        >
                            {{ detailsVisible(scene.id) ? 'Hide details' : 'Details & dialogue' }}
                        </button>
                    </div>

                    <p
                        v-if="scene.video_error_message || sceneVideoStates[scene.id]?.job?.error_message"
                        class="rounded-md border border-red-200 bg-red-50 p-2 text-xs text-red-700"
                    >
                        {{ scene.video_error_message || sceneVideoStates[scene.id]?.job?.error_message }}
                    </p>
                    <p
                        v-if="scene.error_message"
                        class="text-xs text-red-600"
                    >
                        {{ scene.error_message }}
                    </p>

                    <div
                        v-if="sceneRecoveryFailure(scene)"
                        class="space-y-2 rounded-md border border-red-200 bg-red-50 p-2 text-xs"
                    >
                        <p class="font-medium text-red-700">
                            {{ sceneRecoveryFailure(scene).job.error_message }}
                        </p>
                        <p
                            v-if="sceneRecoveryFailure(scene).recovery.final_prompt"
                            class="text-red-600"
                        >
                            Last attempted prompt: {{ sceneRecoveryFailure(scene).recovery.final_prompt }}
                        </p>
                        <TextArea
                            :id="`recovery-failed-prompt-${scene.id}`"
                            v-model="recoveryForm.image_prompt"
                            rows="3"
                            label="Adjusted prompt"
                            description="Edit the prompt and retry the image generation with it."
                            :error="recoveryForm.errors.image_prompt"
                        />
                        <div>
                            <BaseButton
                                variant="outline"
                                class="!py-1.5 text-xs"
                                :disabled="recoveryForm.processing"
                                @click="regenerateSceneImage(scene)"
                            >
                                Retry generation
                            </BaseButton>
                        </div>
                    </div>

                    <div
                        v-if="scene.image_prompt_adjusted"
                        class="space-y-2 rounded-md border border-amber-200 bg-amber-50 p-2 text-xs"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-medium text-amber-700">Prompt adjusted for safety</span>
                            <button
                                type="button"
                                class="font-medium text-amber-700 hover:text-amber-900"
                                @click="toggleRecoveryPanel(scene, scene.adjusted_image_prompt)"
                            >
                                {{ recoveryPanelVisible(scene) ? 'Hide' : 'View & edit prompts' }}
                            </button>
                        </div>
                        <div
                            v-if="recoveryPanelVisible(scene)"
                            class="space-y-2"
                        >
                            <p class="text-gray-600">
                                <span class="font-semibold text-gray-700">Original prompt: </span>
                                {{ scene.original_image_prompt }}
                            </p>
                            <p class="text-gray-600">
                                <span class="font-semibold text-gray-700">Adjusted prompt (used): </span>
                                {{ scene.adjusted_image_prompt }}
                            </p>
                            <TextArea
                                :id="`recovery-success-prompt-${scene.id}`"
                                v-model="recoveryForm.image_prompt"
                                rows="3"
                                label="Edit adjusted prompt"
                                description="Edit the prompt and regenerate the image with it."
                                :error="recoveryForm.errors.image_prompt"
                            />
                            <div>
                                <BaseButton
                                    variant="outline"
                                    class="!py-1.5 text-xs"
                                    :disabled="recoveryForm.processing"
                                    @click="regenerateSceneImage(scene)"
                                >
                                    Regenerate with this prompt
                                </BaseButton>
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="detailsVisible(scene.id)"
                        class="space-y-3 rounded-md border border-gray-100 bg-gray-50 p-3"
                    >
                        <div class="space-y-1 text-sm">
                            <p>
                                <span class="text-xs font-semibold uppercase tracking-wide text-gray-400">Image prompt: </span>
                                <span class="text-gray-700">{{ scene.image_prompt }}</span>
                            </p>
                        </div>

                        <div class="border-t border-gray-200 pt-2">
                            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500">
                                Dialogue lines
                            </h4>
                            <ul class="mt-2 space-y-2 text-sm text-gray-700">
                                <li
                                    v-for="line in scene.dialogue_lines"
                                    :key="line.id"
                                >
                                    <form
                                        v-if="editingLineId === line.id"
                                        class="space-y-3 rounded-md border border-gray-200 bg-white p-3"
                                        @submit.prevent="submitEditLine(scene)"
                                    >
                                        <SelectInput
                                            :id="`line-speaker-${line.id}`"
                                            v-model="editLineForm.character_id"
                                            label="Speaker"
                                        >
                                            <option value="">
                                                Narrator (no character)
                                            </option>
                                            <option
                                                v-for="character in characters"
                                                :key="character.id"
                                                :value="character.id"
                                            >
                                                {{ character.name }}
                                            </option>
                                        </SelectInput>
                                        <TextInput
                                            :id="`line-text-${line.id}`"
                                            v-model="editLineForm.text"
                                            type="text"
                                            required
                                            maxlength="5000"
                                            label="Line text"
                                            :error="editLineForm.errors.text"
                                        />
                                        <TextInput
                                            :id="`line-emotion-${line.id}`"
                                            v-model="editLineForm.emotion"
                                            type="text"
                                            maxlength="40"
                                            label="Emotion"
                                            description="Optional delivery emotion, e.g. excited, whispering (max 40 characters)."
                                            :error="editLineForm.errors.emotion"
                                            class="w-full sm:w-64"
                                        />
                                        <TextArea
                                            :id="`line-voice-${line.id}`"
                                            v-model="editLineForm.voice_instructions"
                                            rows="2"
                                            maxlength="4096"
                                            label="Voice instructions"
                                            description="Optional direction for how this line should sound (max 4096 characters)."
                                            :error="editLineForm.errors.voice_instructions"
                                        />
                                        <div class="flex items-center gap-3">
                                            <BaseButton
                                                type="submit"
                                                variant="outline"
                                                :disabled="editLineForm.processing"
                                            >
                                                Save line
                                            </BaseButton>
                                            <button
                                                type="button"
                                                class="text-sm text-gray-500 hover:text-gray-800"
                                                @click="editingLineId = null"
                                            >
                                                Cancel
                                            </button>
                                            <FieldError :error="editLineForm.errors.character_id" />
                                        </div>
                                    </form>
                                    <div
                                        v-else
                                        class="flex items-start justify-between gap-3"
                                    >
                                        <div class="min-w-0">
                                            <p class="flex flex-wrap items-center gap-2">
                                                <strong class="text-gray-900">{{ line.character_name ?? 'Narrator' }}:</strong>
                                                <span>{{ line.text }}</span>
                                                <span
                                                    class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                                                    :class="line.emotion ? 'bg-indigo-50 text-indigo-700' : 'bg-gray-100 text-gray-600'"
                                                >
                                                    {{ line.emotion ?? (line.character_id ? 'neutral' : 'narrator') }}
                                                </span>
                                            </p>
                                            <p
                                                v-if="line.voice_instructions"
                                                class="mt-0.5 text-xs text-gray-500"
                                            >
                                                {{ line.voice_instructions }}
                                            </p>
                                            <p class="mt-0.5 text-xs text-gray-400">
                                                Voice: {{ voiceLabelFor(line.character_id) }}
                                            </p>
                                        </div>
                                        <div class="flex shrink-0 gap-2">
                                            <button
                                                type="button"
                                                class="text-xs text-indigo-600 hover:text-indigo-800"
                                                @click="startEditLine(line)"
                                            >
                                                Edit
                                            </button>
                                            <button
                                                type="button"
                                                class="text-xs text-red-600 hover:text-red-800"
                                                @click="destroyLine(scene, line)"
                                            >
                                                Remove
                                            </button>
                                        </div>
                                    </div>
                                </li>
                                <li
                                    v-if="scene.dialogue_lines.length === 0"
                                    class="text-xs italic text-gray-400"
                                >
                                    No dialogue lines.
                                </li>
                            </ul>
                            <AddDialogueLine
                                :project="project"
                                :video="video"
                                :scene="scene"
                                :characters="characters"
                            />
                        </div>
                    </div>

                    <form
                        v-if="editingSceneId === scene.id"
                        class="space-y-3 rounded-md border border-gray-200 bg-gray-50 p-3"
                        @submit.prevent="submitEditScene"
                    >
                        <TextInput
                            :id="`duration-${scene.id}`"
                            v-model.number="editSceneForm.duration_seconds"
                            type="number"
                            label="Duration (seconds, 0.5–120)"
                            required
                            step="0.5"
                            min="0.5"
                            max="120"
                            class="w-full sm:w-40"
                            :error="editSceneForm.errors.duration_seconds"
                        />
                        <TextArea
                            :id="`background-${scene.id}`"
                            v-model="editSceneForm.background_description"
                            label="Background description"
                            rows="2"
                            required
                            :error="editSceneForm.errors.background_description"
                        />
                        <TextArea
                            :id="`prompt-${scene.id}`"
                            v-model="editSceneForm.image_prompt"
                            label="Image prompt"
                            rows="2"
                            required
                            :error="editSceneForm.errors.image_prompt"
                        />
                        <TextArea
                            :id="`motion-action-${scene.id}`"
                            v-model="editSceneForm.motion_action"
                            label="Motion — character action"
                            rows="2"
                            description="What the characters physically DO in this scene (used to animate the clip)."
                            :error="editSceneForm.errors.motion_action"
                        />
                        <TextArea
                            :id="`motion-camera-${scene.id}`"
                            v-model="editSceneForm.motion_camera"
                            label="Motion — camera"
                            rows="1"
                            :error="editSceneForm.errors.motion_camera"
                        />
                        <TextArea
                            :id="`motion-environment-${scene.id}`"
                            v-model="editSceneForm.motion_environment"
                            label="Motion — environment"
                            rows="1"
                            :error="editSceneForm.errors.motion_environment"
                        />
                        <TextArea
                            :id="`narration-${scene.id}`"
                            v-model="editSceneForm.narration_text"
                            label="Narration text"
                            rows="2"
                            :error="editSceneForm.errors.narration_text"
                        />
                        <BaseButton
                            type="submit"
                            :disabled="editSceneForm.processing"
                        >
                            Save scene
                        </BaseButton>
                    </form>
                </div>
            </article>
        </div>

        <CollapsibleSection
            title="Add scene"
            section-key="storyboard-add-scene"
            :default-expanded="scenes.length === 0"
            class="mt-6"
        >
            <form
                class="max-w-2xl space-y-4"
                @submit.prevent="submitAddScene"
            >
                <TextInput
                    id="add-duration"
                    v-model.number="addSceneForm.duration_seconds"
                    type="number"
                    label="Duration (seconds, 0.5–120)"
                    required
                    step="0.5"
                    min="0.5"
                    max="120"
                    class="w-full sm:w-40"
                    :error="addSceneForm.errors.duration_seconds"
                />
                <TextArea
                    id="add-background"
                    v-model="addSceneForm.background_description"
                    label="Background description"
                    rows="2"
                    required
                    :error="addSceneForm.errors.background_description"
                />
                <TextArea
                    id="add-prompt"
                    v-model="addSceneForm.image_prompt"
                    label="Image prompt"
                    rows="2"
                    required
                    :error="addSceneForm.errors.image_prompt"
                />
                <TextArea
                    id="add-narration"
                    v-model="addSceneForm.narration_text"
                    label="Narration text"
                    rows="2"
                    :error="addSceneForm.errors.narration_text"
                />
                <BaseButton
                    type="submit"
                    :disabled="addSceneForm.processing"
                >
                    Add scene
                </BaseButton>
            </form>
        </CollapsibleSection>
    </AppLayout>
</template>
