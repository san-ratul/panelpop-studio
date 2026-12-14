<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import FieldError from '@/Components/Form/FieldError.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import TextArea from '@/Components/Form/TextArea.vue';
import TextInput from '@/Components/Form/TextInput.vue';

const props = defineProps({
    authUser: { type: Object, default: null },
    profiles: { type: Array, default: () => [] },
    samples: { type: Array, default: () => [] },
    presets: { type: Array, default: () => [] },
    speedOptions: { type: Array, default: () => [] },
    ttsProvider: { type: String, default: null },
    capabilities: { type: Object, default: () => ({}) },
    maxSampleMb: { type: Number, default: 20 },
});

const PRESET_CATEGORIES = [
    { key: 'male', label: 'Adult Male' },
    { key: 'female', label: 'Adult Female' },
    { key: 'child-boy', label: 'Child Boy' },
    { key: 'child-girl', label: 'Child Girl' },
];

const presetsByCategory = computed(() =>
    PRESET_CATEGORIES.map((category) => ({
        ...category,
        presets: props.presets.filter((preset) => preset.category === category.key),
    })).filter((group) => group.presets.length > 0),
);

const previewingSlug = ref(null);
const previewError = ref('');
const comparingGroup = ref(null);
let presetAudio = null;
let compareQueue = [];

function stopPresetAudio() {
    if (presetAudio) {
        presetAudio.pause();
        presetAudio.removeAttribute('src');
        presetAudio.load();
        presetAudio = null;
    }
    previewingSlug.value = null;
}

function playPreset(preset, onEnded = null) {
    stopPresetAudio();
    previewError.value = '';
    previewingSlug.value = preset.slug;
    presetAudio = new Audio(route('voice-studio.presets.preview', { slug: preset.slug }));
    presetAudio.onended = () => {
        previewingSlug.value = null;
        if (onEnded) {
            onEnded();
        }
    };
    presetAudio.play().catch(() => {
        previewingSlug.value = null;
        comparingGroup.value = null;
        previewError.value = 'Preview failed — the local VoxCPM2 service must be running to synthesize a new preview.';
    });
}

function previewPreset(preset) {
    if (comparingGroup.value !== null) {
        stopComparing();
        return;
    }

    if (previewingSlug.value === preset.slug) {
        stopPresetAudio();
        return;
    }

    playPreset(preset);
}

// Compare Voices: queues every preset of a category and plays them one
// after another, so the voices can be compared back to back.
function compareCategory(group) {
    if (comparingGroup.value === group.key) {
        stopComparing();
        return;
    }

    comparingGroup.value = group.key;
    compareQueue = [...group.presets];
    playNextInQueue();
}

function playNextInQueue() {
    if (compareQueue.length === 0) {
        stopComparing();
        return;
    }

    const preset = compareQueue.shift();
    playPreset(preset, () => playNextInQueue());
}

function stopComparing() {
    compareQueue = [];
    comparingGroup.value = null;
    stopPresetAudio();
}

onBeforeUnmount(() => {
    stopComparing();
});

const sampleOptions = computed(() => props.samples);

function deleteSample(sample) {
    if (!confirm('Delete this voice sample?')) return;
    router.delete(route('voice-studio.samples.destroy', [sample.id]), { preserveScroll: true });
}

const supportsCustomVoices = computed(() => Boolean(props.capabilities.supports_custom_voices));
const cloningCapable = computed(() => props.ttsProvider === 'voxcpm2');

const tab = ref('presets');

const sampleForm = useForm({ sample: null });
const consent = ref(false);

function onSamplePicked(event) {
    sampleForm.sample = event.target.files[0] ?? null;
}

function uploadSample() {
    if (!sampleForm.sample) return;
    sampleForm
        .transform((data) => ({ sample: data.sample }))
        .post(route('voice-studio.samples.store'), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => { sampleForm.reset(); },
        });
}

const cloneForm = useForm({
    name: '',
    description: '',
    kind: 'cloned',
    voice_sample_id: '',
    reference_text: '',
    language: 'en',
    accent: '',
    gender: '',
    consent: false,
});

function createVoice() {
    cloneForm
        .transform((data) => ({
            ...data,
            consent: data.kind === 'cloned' ? data.consent : undefined,
        }))
        .post(route('voice-studio.profiles.store'), {
            preserveScroll: true,
            onSuccess: () => {
                cloneForm.reset();
                consent.value = false;
                tab.value = 'library';
            },
        });
}

const editingProfile = ref(null);
const editForm = useForm({ name: '', description: '' });

function startEdit(profile) {
    editingProfile.value = profile.id;
    editForm.name = profile.name;
    editForm.description = profile.description ?? '';
}

function saveEdit(profile) {
    editForm.patch(route('voice-studio.profiles.update', [profile.id]), { preserveScroll: true, onSuccess: () => { editingProfile.value = null; } });
}

function deleteVoice(profile) {
    if (!confirm(`Delete the voice "${profile.name}"? Characters referencing it keep their own settings; newly assigned work falls back to the provider default voice.`)) return;
    router.delete(route('voice-studio.profiles.destroy', [profile.id]), { preserveScroll: true });
}

function preview(profile) {
    const audio = new Audio(profile.preview_url);
    audio.play();
}

// Preset (ElevenLabs) profile creation: provider-side voice id.
const presetForm = useForm({
    name: '',
    description: '',
    kind: 'preset',
    provider_voice_id: '',
    gender: '',
});

function createPresetVoice() {
    presetForm.post(route('voice-studio.profiles.store'), {
        preserveScroll: true,
        onSuccess: () => {
            presetForm.reset();
            tab.value = 'library';
        },
    });
}
</script>

<template>
    <AppLayout title="Voice Studio">
        <div class="mx-auto max-w-5xl px-4 py-6">
            <section class="mb-4 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    TTS provider: {{ props.ttsProvider ?? 'not configured' }}
                </h2>
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ props.capabilities.note }}</p>
            </section>

            <div class="mb-4 flex gap-2">
                <button
                    v-for="t in ['presets', 'library', 'clone', 'samples']"
                    :key="t"
                    type="button"
                    :class="[
                        'rounded-full px-4 py-1.5 text-sm font-medium',
                        tab === t ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200',
                    ]"
                    @click="tab = t"
                >
                    {{ t === 'presets' ? 'Preset Voices' : t === 'library' ? 'My Voice Library' : t === 'clone' ? 'Create Voice' : 'Voice Samples' }}
                </button>
            </div>

            <!-- Preset library -->
            <section v-if="tab === 'presets'" class="space-y-4">
                <div class="rounded bg-gray-50 p-3 text-xs text-gray-600 dark:bg-gray-700/40 dark:text-gray-300">
                    Ten built-in local voices (free, synthesized on your GPU). Each card shows its own speaking speed —
                    every preset carries an independently tuned voice sample, transcript and generation settings.
                    Preview a voice before assigning it to a character or narrator.
                    <span class="mt-1 block">Child presets are synthesized childlike character voices (tuned voice
                    conditioning) — no real child's voice was used, and childlike delivery should always be previewed
                    before use.</span>
                </div>
                <div v-for="group in presetsByCategory" :key="group.key">
                    <div class="mb-2 flex items-center justify-between">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ group.label }}</h3>
                        <button
                            type="button"
                            class="text-xs font-medium text-blue-600 hover:text-blue-800 dark:text-blue-400"
                            @click="compareCategory(group)"
                        >
                            {{ comparingGroup === group.key ? 'Stop comparing' : 'Compare voices' }}
                        </button>
                    </div>
                    <div class="grid gap-3 md:grid-cols-2">
                        <div
                            v-for="preset in group.presets"
                            :key="preset.slug"
                            class="flex flex-col rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <h4 class="font-semibold text-gray-800 dark:text-gray-100">{{ preset.label }}</h4>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ preset.description }}</p>
                                    <p class="mt-1 text-[10px] text-gray-400">
                                        speed {{ preset.speed.toFixed(2) }}x
                                        <template v-if="preset.cfg_value"> · cfg {{ preset.cfg_value }}</template>
                                        <template v-if="preset.inference_timesteps"> · {{ preset.inference_timesteps }} timesteps</template>
                                    </p>
                                </div>
                                <span
                                    v-if="!preset.sample_ready"
                                    class="rounded bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-700 dark:bg-amber-900/40 dark:text-amber-300"
                                >sample missing</span>
                            </div>
                            <div class="mt-3 flex gap-2">
                                <BaseButton
                                    variant="secondary"
                                    size="sm"
                                    :disabled="!preset.sample_ready"
                                    @click="previewPreset(preset)"
                                >
                                    {{ previewingSlug === preset.slug ? 'Stop' : 'Play Preview' }}
                                </BaseButton>
                                <span
                                    v-if="comparingGroup === group.key && previewingSlug === preset.slug"
                                    class="self-center text-[10px] font-semibold text-blue-600 dark:text-blue-400"
                                >comparing…</span>
                                <a
                                    class="inline-flex items-center rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700"
                                    :href="route('characters.index')"
                                >
                                    Use in project
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
                <p v-if="previewError" class="rounded bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-900/20 dark:text-amber-200">{{ previewError }}</p>
            </section>

            <!-- Library -->
            <section v-if="tab === 'library'" class="space-y-3">
                <div v-if="!profiles.length" class="rounded-lg border border-gray-200 bg-white p-6 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                    No custom voices yet. Create one from a voice sample (or save a provider voice id).
                </div>
                <div v-for="profile in profiles" :key="profile.id" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <div class="flex items-center gap-2">
                                <template v-if="editingProfile === profile.id">
                                    <TextInput v-model="editForm.name" class="w-48" />
                                    <FieldError :message="editForm.errors.name" />
                                </template>
                                <h3 class="font-semibold text-gray-800 dark:text-gray-100">{{ profile.name }}</h3>
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase"
                                    :class="profile.kind === 'cloned' ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300'">
                                    {{ profile.kind }}
                                </span>
                            </div>
                            <template v-if="editingProfile === profile.id">
                                <TextArea v-model="editForm.description" :rows="2" class="mt-2 w-full" />
                                <div class="mt-2 flex gap-2">
                                    <BaseButton variant="primary" @click="saveEdit(profile)">Save</BaseButton>
                                    <BaseButton variant="secondary" @click="editingProfile = null">Cancel</BaseButton>
                                </div>
                            </template>
                            <p v-else-if="profile.description" class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ profile.description }}</p>
                            <p class="mt-0.5 text-[10px] text-gray-400">
                                {{ profile.provider }}{{ profile.model ? ` · ${profile.model}` : '' }}
                                <template v-if="profile.language"> · {{ profile.language }}</template>
                                <template v-if="profile.gender"> · {{ profile.gender }}</template>
                                <template v-if="profile.consent_confirmed_at"> · consent recorded</template>
                            </p>
                        </div>
                        <div class="flex gap-2">
                            <BaseButton variant="secondary" @click="preview(profile)">Preview</BaseButton>
                            <BaseButton variant="secondary" @click="startEdit(profile)">Rename</BaseButton>
                            <BaseButton variant="danger" @click="deleteVoice(profile)">Delete</BaseButton>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Clone flow -->
            <section v-else-if="tab === 'clone'" class="space-y-4">
                <div v-if="!supportsCustomVoices" class="rounded bg-amber-50 p-4 text-sm text-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                    The configured TTS provider does not support custom voices. Switch to Local VoxCPM2 (Settings → AI Providers, TTS → voxcpm2) or ElevenLabs.
                </div>
                <template v-else>
                    <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <h3 class="mb-3 text-sm font-semibold text-gray-800 dark:text-gray-100">Clone a voice (reference audio)</h3>
                        <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
                            {{ capabilities.method === 'reference_audio_cloning'
                                ? 'VoxCPM2 clones zero-shot from the uploaded sample + its transcript. The model keeps no permanent voice — your library stores the reference.'
                                : 'Save an ElevenLabs voice id (created via the ElevenLabs dashboard/API) as a reusable profile.' }}
                        </p>
                        <div class="grid gap-3 md:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Voice name</label>
                                <TextInput v-model="cloneForm.name" class="w-full" />
                                <FieldError :message="cloneForm.errors.name" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Voice sample</label>
                                <SelectInput v-model="cloneForm.voice_sample_id" class="w-full">
                                    <option value="">Choose an uploaded sample…</option>
                                    <option v-for="sample in sampleOptions" :key="sample.id" :value="sample.id">
                                        Sample #{{ sample.id }} — {{ sample.duration_ms ? (sample.duration_ms / 1000).toFixed(1) + 's' : 'unknown length' }}
                                    </option>
                                </SelectInput>
                                <FieldError :message="cloneForm.errors.voice_sample_id" />
                            </div>
                            <div class="md:col-span-2">
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">
                                    Sample transcript{{ cloningCapable ? ' (required for best cloning quality)' : '' }}
                                </label>
                                <TextArea v-model="cloneForm.reference_text" :rows="2" class="w-full" placeholder="What the person says in the sample, written out verbatim." />
                                <FieldError :message="cloneForm.errors.reference_text" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Language</label>
                                <TextInput v-model="cloneForm.language" class="w-full" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Gender (optional)</label>
                                <SelectInput v-model="cloneForm.gender" class="w-full">
                                    <option value="">Unspecified</option>
                                    <option value="female">Female</option>
                                    <option value="male">Male</option>
                                    <option value="neutral">Neutral</option>
                                </SelectInput>
                            </div>
                            <div class="md:col-span-2">
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Notes</label>
                                <TextInput v-model="cloneForm.description" class="w-full" />
                            </div>
                        </div>

                        <div class="mt-4 rounded bg-gray-50 p-3 dark:bg-gray-700/40">
                            <label class="flex items-start gap-2 text-xs text-gray-700 dark:text-gray-200">
                                <input v-model="cloneForm.consent" type="checkbox" class="mt-0.5" />
                                <span>
                                    I confirm I own this voice or have the voice owner's explicit permission to create a synthetic copy.
                                    Cloning a real person's voice without consent is not permitted.
                                </span>
                            </label>
                        </div>
                        <BaseButton class="mt-4" variant="primary" :disabled="!cloneForm.name || (cloningCapable && !cloneForm.voice_sample_id) || !cloneForm.consent || cloneForm.processing" @click="createVoice">
                            Create cloned voice
                        </BaseButton>
                    </div>

                    <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                        <h3 class="mb-3 text-sm font-semibold text-gray-800 dark:text-gray-100">Save a provider voice id (ElevenLabs)</h3>
                        <div class="grid gap-3 md:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Profile name</label>
                                <TextInput v-model="presetForm.name" class="w-full" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">ElevenLabs voice id</label>
                                <TextInput v-model="presetForm.provider_voice_id" class="w-full" />
                            </div>
                            <div class="md:col-span-2">
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Notes</label>
                                <TextInput v-model="presetForm.description" class="w-full" />
                            </div>
                        </div>
                        <BaseButton class="mt-4" variant="primary" :disabled="!presetForm.name || !presetForm.provider_voice_id || presetForm.processing" @click="createPresetVoice">
                            Save provider voice
                        </BaseButton>
                    </div>
                </template>
            </section>

            <!-- Samples -->
            <section v-else class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="mb-3 text-sm font-semibold text-gray-800 dark:text-gray-100">Voice samples</h3>
                <div class="flex items-center gap-3">
                    <input type="file" accept="audio/*,.wav,.mp3,.flac,.ogg,.m4a,.aac" class="text-sm" @change="onSamplePicked" />
                    <BaseButton variant="primary" :disabled="!sampleForm.sample || sampleForm.processing" @click="uploadSample">Upload</BaseButton>
                </div>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    WAV, MP3, FLAC, OGG, M4A or AAC up to {{ props.maxSampleMb }} MB. Stored privately — never publicly accessible.
                    A short clean sample (10–30 seconds) gives the best cloning quality.
                </p>
                <FieldError :message="sampleForm.errors.sample" />
                <ul class="mt-4 space-y-2">
                    <li v-if="!sampleOptions.length" class="text-xs text-gray-500 dark:text-gray-400">No samples uploaded yet.</li>
                    <li v-for="sample in sampleOptions" :key="sample.id" class="flex items-center justify-between rounded border border-gray-100 px-3 py-2 text-xs dark:border-gray-700">
                        <span class="truncate">{{ sample.name }} — {{ sample.duration_ms ? (sample.duration_ms / 1000).toFixed(1) + 's' : 'unknown length' }}</span>
                        <button type="button" class="text-gray-400 hover:text-red-500" @click="deleteSample(sample)">✕</button>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>

