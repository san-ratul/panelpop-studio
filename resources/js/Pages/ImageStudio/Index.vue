<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import CollapsibleSection from '@/Components/CollapsibleSection.vue';
import JobReports from '@/Components/JobReports.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import TextArea from '@/Components/Form/TextArea.vue';
import TextInput from '@/Components/Form/TextInput.vue';
import FieldError from '@/Components/Form/FieldError.vue';

const props = defineProps({
    authUser: { type: Object, default: null },
    project: { type: Object, required: true },
    gallery: { type: Array, default: () => [] },
    jobs: { type: Array, default: () => [] },
    jobsActive: { type: Boolean, default: false },
    providers: { type: Array, default: () => [] },
    prompts: { type: Array, default: () => [] },
    characters: { type: Array, default: () => [] },
});

const selectedProviderSlug = ref(props.providers.find((p) => p.current)?.slug ?? props.providers[0]?.slug ?? '');
const selectedProvider = computed(() => props.providers.find((p) => p.slug === selectedProviderSlug.value) ?? null);
const caps = computed(() => selectedProvider.value?.capabilities ?? {});

const supports = (flag) => Boolean(caps.value[flag]);

const PRESETS = {
    fast_draft: { label: 'Fast Draft', width: 1024, height: 1024, steps: 20, guidance: 3.0, num_images: 1 },
    balanced: { label: 'Balanced', width: 1024, height: 1024, steps: 30, guidance: 3.0, num_images: 1 },
    high_quality: { label: 'High Quality', width: 1024, height: 1024, steps: 50, guidance: 3.0, num_images: 1 },
    character_design: { label: 'Character Design', width: 1024, height: 1024, steps: 30, guidance: 3.0, num_images: 2 },
    portrait: { label: 'Portrait (9:16)', width: 1024, height: 1536, steps: 30, guidance: 3.0, num_images: 1 },
    landscape: { label: 'Landscape', width: 1536, height: 1024, steps: 30, guidance: 3.0, num_images: 1 },
    square: { label: 'Square', width: 1024, height: 1024, steps: 30, guidance: 3.0, num_images: 1 },
};

const seedMode = ref('random');

const form = useForm({
    provider: '',
    preset: 'balanced',
    prompt: '',
    negative_prompt: '',
    width: 1024,
    height: 1024,
    steps: 30,
    guidance: 3.0,
    seed: null,
    num_images: 1,
    save_prompt: false,
    label: '',
});

watch(selectedProviderSlug, (slug) => {
    form.provider = slug;
});

form.provider = selectedProviderSlug.value;

const advancedOpen = ref(false);

// Preset selection adjusts the documented defaults; any value the user then
// edits stays (presets never silently overwrite custom values after the
// explicit selection moment).
function applyPreset(name) {
    const preset = PRESETS[name];
    if (!preset || !selectedProvider.value) return;

    const cap = caps.value;
    form.preset = name;
    form.width = Math.min(Math.max(preset.width, cap.min_width ?? 256), cap.max_width ?? 2048);
    form.height = Math.min(Math.max(preset.height, cap.min_height ?? 256), cap.max_height ?? 2048);
    if (supports('steps')) form.steps = preset.steps;
    if (supports('guidance')) form.guidance = preset.guidance;
    if (supports('batch')) form.num_images = Math.min(preset.num_images, 4);
    else form.num_images = 1;
}

watch(selectedProviderSlug, () => applyPreset(form.preset));

function reusePrompt(entry) {
    form.prompt = entry.prompt ?? '';
    form.negative_prompt = entry.negative_prompt ?? '';
    form.preset = 'custom';
}

function reuseAsset(asset) {
    form.prompt = asset.prompt ?? '';
    form.negative_prompt = asset.negative_prompt ?? '';
    if (asset.width && asset.height) {
        form.width = asset.width;
        form.height = asset.height;
    }
    if (asset.steps != null && supports('steps')) form.steps = asset.steps;
    if (asset.guidance != null && supports('guidance')) form.guidance = asset.guidance;
    if (asset.seed != null && supports('seed')) {
        form.seed = asset.seed;
        seedMode.value = 'fixed';
    }
    form.preset = 'custom';
}

function generate() {
    const payload = { ...form };
    payload.seed = seedMode.value === 'fixed' && form.seed != null && form.seed !== '' ? form.seed : null;
    if (!supports('negative_prompt')) payload.negative_prompt = null;
    if (!supports('steps')) payload.steps = null;
    if (!supports('guidance')) payload.guidance = null;
    if (!supports('seed')) payload.seed = null;
    if (!supports('batch')) payload.num_images = 1;

    form
        .transform(() => payload)
        .post(route('studio.generate', [props.project.id]), {
            preserveScroll: true,
            onSuccess: () => startPolling(),
        });
}

function savePrompt() {
    router.post(
        route('studio.prompts.store', [props.project.id]),
        {
            label: form.label || form.prompt.slice(0, 60),
            prompt: form.prompt,
            negative_prompt: form.negative_prompt,
        },
        { preserveScroll: true },
    );
}

function deletePrompt(prompt) {
    if (!confirm('Remove this saved prompt?')) return;
    router.delete(route('studio.prompts.destroy', [props.project.id, prompt.id]), { preserveScroll: true });
}

function deleteAsset(asset) {
    if (!confirm('Delete this studio image permanently?')) return;
    router.delete(route('studio.assets.destroy', [props.project.id, asset.id]), { preserveScroll: true });
}

function useAsReference(asset) {
    const characterId = promptWindow.value;
    router.post(
        route('studio.assets.use-as-reference', [props.project.id, asset.id]),
        { character_id: characterId },
        { preserveScroll: true },
    );
}

const promptWindow = ref(null);
const referenceTargetAsset = ref(null);

function openReferencePicker(asset) {
    referenceTargetAsset.value = asset;
}

function confirmReference() {
    if (referenceTargetAsset.value === null || promptWindow.value === null) return;
    router.post(
        route('studio.assets.use-as-reference', [props.project.id, referenceTargetAsset.value.id]),
        { character_id: promptWindow.value },
        { preserveScroll: true },
    );
    referenceTargetAsset.value = null;
}

const selectedAsset = ref(null);

const activeJob = computed(() => props.jobs.find((job) => ['queued', 'running'].includes(job.status)) ?? null);
const latestJob = computed(() => props.jobs[0] ?? null);

const pollTimer = ref(null);

function startPolling() {
    if (pollTimer.value !== null) return;
    pollTimer.value = setInterval(() => {
        router.reload({
            only: ['jobs', 'jobsActive', 'gallery'],
        });
    }, 3000);
}

function stopPolling() {
    if (pollTimer.value !== null) {
        clearInterval(pollTimer.value);
        pollTimer.value = null;
    }
}

watch(() => props.jobsActive, (active) => {
    if (!active) stopPolling();
}, { immediate: true });

onBeforeUnmount(stopPolling);
</script>

<template>
    <AppLayout :project="props.project" title="Image Studio">
        <div class="mx-auto max-w-7xl px-4 py-6 lg:grid lg:grid-cols-[420px,1fr] lg:gap-8">
            <!-- Controls column -->
            <div class="space-y-4">
                <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Provider</h2>
                    <div v-if="providers.length === 0" class="rounded bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                        No Image Studio-capable provider is configured. Add an image provider in Settings → AI Providers (Local MOSS-Image-SFT or a supported cloud provider).
                    </div>
                    <template v-else>
                        <SelectInput v-model="selectedProviderSlug" class="w-full">
                            <option v-for="provider in providers" :key="provider.slug" :value="provider.slug">
                                {{ provider.label }}{{ provider.model ? ` — ${provider.model}` : '' }}
                            </option>
                        </SelectInput>
                        <p v-if="selectedProvider?.local" class="mt-2 text-xs text-emerald-700 dark:text-emerald-400">
                            Local GPU generation — no cloud API cost. GPU jobs are serialized automatically.
                        </p>
                        <p v-if="caps.notes" class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ caps.notes }}</p>
                    </template>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Preset</h2>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="(preset, key) in PRESETS"
                            :key="key"
                            type="button"
                            :class="[
                                'rounded-full border px-3 py-1 text-xs font-medium transition',
                                form.preset === key
                                    ? 'border-blue-600 bg-blue-600 text-white'
                                    : 'border-gray-300 text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700',
                            ]"
                            :disabled="!providers.length"
                            @click="applyPreset(key)"
                        >
                            {{ preset.label }}
                        </button>
                    </div>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Presets fill the documented defaults — adjust anything after selecting one.</p>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Prompt</h2>
                    <div class="space-y-3">
                        <div>
                            <TextArea v-model="form.prompt" :rows="5" class="w-full" placeholder="Describe the image to generate… (sent verbatim)" />
                            <FieldError :message="form.errors.prompt" />
                        </div>
                        <div v-if="supports('negative_prompt')">
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Negative prompt</label>
                            <TextArea v-model="form.negative_prompt" :rows="2" class="w-full" placeholder="What to avoid…" />
                            <FieldError :message="form.errors.negative_prompt" />
                        </div>

                        <div v-if="characters.length" class="rounded bg-gray-50 p-2 text-xs dark:bg-gray-700/40">
                            <span class="font-medium text-gray-600 dark:text-gray-300">Insert character description:</span>
                            <button
                                v-for="character in characters"
                                :key="character.id"
                                type="button"
                                class="ml-2 text-blue-600 hover:underline dark:text-blue-400"
                                @click="form.prompt += (form.prompt ? ' ' : '') + character.name"
                            >
                                {{ character.name }}
                            </button>
                        </div>

                        <div class="flex items-center gap-2">
                            <BaseButton variant="primary" :disabled="!providers.length || form.processing || jobsActive" @click="generate">
                                {{ jobsActive ? 'Generation running…' : 'Generate' }}
                            </BaseButton>
                        </div>
                        <p v-if="form.errors.provider" class="text-xs text-red-600">{{ form.errors.provider }}</p>
                    </div>
                </section>

                <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Settings</h2>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Width</label>
                            <TextInput v-model="form.width" type="number" :min="caps.min_width ?? 256" :max="caps.max_width ?? 2048" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Height</label>
                            <TextInput v-model="form.height" type="number" :min="caps.min_height ?? 256" :max="caps.max_height ?? 2048" />
                        </div>
                        <template v-if="supports('steps')">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Steps</label>
                                <TextInput v-model="form.steps" type="number" :min="caps.min_steps ?? 1" :max="caps.max_steps ?? 100" />
                            </div>
                        </template>
                        <template v-if="supports('guidance')">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Guidance (CFG)</label>
                                <TextInput v-model="form.guidance" type="number" step="0.1" :min="caps.min_guidance ?? 1" :max="caps.max_guidance ?? 10" />
                            </div>
                        </template>
                        <template v-if="supports('seed')">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Seed</label>
                                <SelectInput v-model="seedMode" class="w-full">
                                    <option value="random">Random</option>
                                    <option value="fixed">Fixed</option>
                                </SelectInput>
                            </div>
                            <div v-if="seedMode === 'fixed'">
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Seed value</label>
                                <TextInput v-model="form.seed" type="number" :min="0" />
                            </div>
                        </template>
                        <template v-if="supports('batch')">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Images per run</label>
                                <TextInput v-model="form.num_images" type="number" :min="1" :max="4" />
                            </div>
                        </template>
                    </div>
                    <FieldError :message="form.errors.width" />
                    <FieldError :message="form.errors.height" />
                    <FieldError :message="form.errors.steps" />
                </section>

                <CollapsibleSection title="Prompt library" :open="true">
                    <ul class="space-y-2">
                        <li v-if="!prompts.length" class="text-xs text-gray-500 dark:text-gray-400">No saved prompts yet.</li>
                        <li v-for="prompt in prompts" :key="prompt.id" class="flex items-center justify-between gap-2 rounded border border-gray-100 px-2 py-1.5 text-xs dark:border-gray-700">
                            <button type="button" class="truncate text-left text-blue-600 hover:underline dark:text-blue-400" @click="reusePrompt(prompt)">
                                {{ prompt.label }}
                            </button>
                            <button type="button" class="text-gray-400 hover:text-red-500" @click="deletePrompt(prompt)">✕</button>
                        </li>
                    </ul>
                    <div class="mt-3 flex items-center gap-2">
                        <TextInput v-model="form.label" placeholder="Save current prompt as…" class="flex-1" />
                        <BaseButton variant="secondary" :disabled="!form.prompt" @click="savePrompt">Save</BaseButton>
                    </div>
                </CollapsibleSection>
            </div>

            <!-- Results column -->
            <div class="mt-6 space-y-4 lg:mt-0">
                <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Generation progress</h2>
                        <span v-if="latestJob" class="text-xs text-gray-500 dark:text-gray-400">Job #{{ latestJob.id }}</span>
                    </div>
                    <div v-if="activeJob" class="mt-3">
                        <div class="h-2 w-full overflow-hidden rounded bg-gray-200 dark:bg-gray-700">
                            <div class="h-full bg-blue-600 transition-all" :style="{ width: `${Math.max(4, activeJob.progress)}%` }" />
                        </div>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ activeJob.status }} — {{ activeJob.progress }}%</p>
                    </div>
                    <div v-else-if="latestJob" class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        Last job: {{ latestJob.status }}
                    </div>
                    <div v-else class="mt-2 text-xs text-gray-500 dark:text-gray-400">No generation run yet.</div>
                </section>

                <JobReports v-if="props.jobs.some((j) => j.status === 'failed')" :jobs="props.jobs.filter((j) => j.status === 'failed')" />

                <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Gallery</h2>
                    <div v-if="!gallery.length" class="text-sm text-gray-500 dark:text-gray-400">Generated images appear here.</div>
                    <div v-else class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4">
                        <figure v-for="asset in gallery" :key="asset.id" class="group relative overflow-hidden rounded border border-gray-200 bg-gray-50 dark:border-gray-700 dark:bg-gray-700">
                            <img :src="asset.url" :alt="asset.prompt?.slice(0, 60) ?? 'Generated image'" class="aspect-square w-full cursor-zoom-in object-cover" @click="selectedAsset = asset" />
                            <figcaption class="flex items-center justify-between gap-1 border-t border-gray-200 px-2 py-1.5 text-[10px] text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                <span class="truncate">{{ asset.provider }}</span>
                                <span class="flex gap-1">
                                    <button type="button" title="Reuse settings" class="hover:text-blue-600" @click="reuseAsset(asset)">↻</button>
                                    <a :href="asset.download_url" title="Download">⬇</a>
                                    <button type="button" title="Set as character reference" @click="openReferencePicker(asset)">👤</button>
                                    <button type="button" title="Delete" class="hover:text-red-500" @click="deleteAsset(asset)">✕</button>
                                </span>
                            </figcaption>
                        </figure>
                    </div>
                </section>
            </div>
        </div>

        <!-- Character reference picker -->
        <div v-if="referenceTargetAsset" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50" @click.self="referenceTargetAsset = null">
            <div class="w-80 rounded-lg bg-white p-4 shadow-lg dark:bg-gray-800">
                <h3 class="mb-3 text-sm font-semibold text-gray-800 dark:text-gray-100">Set as character reference</h3>
                <SelectInput v-model="promptWindow" class="w-full">
                    <option :value="null" disabled>Choose a character…</option>
                    <option v-for="character in characters" :key="character.id" :value="character.id">{{ character.name }}</option>
                </SelectInput>
                <div class="mt-4 flex justify-end gap-2">
                    <BaseButton variant="secondary" @click="referenceTargetAsset = null">Cancel</BaseButton>
                    <BaseButton variant="primary" :disabled="!promptWindow" @click="confirmReference">Use</BaseButton>
                </div>
            </div>
        </div>

        <!-- Detail modal -->
        <div v-if="selectedAsset" class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-6" @click.self="selectedAsset = null">
            <div class="max-h-full w-full max-w-4xl overflow-auto rounded-lg bg-white p-4 shadow-lg dark:bg-gray-800">
                <img :src="selectedAsset.url" :alt="selectedAsset.prompt" class="mx-auto max-h-[70vh] rounded" />
                <dl class="mt-4 grid grid-cols-2 gap-2 text-xs text-gray-600 dark:text-gray-300">
                    <div><dt class="font-semibold">Provider</dt><dd>{{ selectedAsset.provider }} / {{ selectedAsset.model }}</dd></div>
                    <div><dt class="font-semibold">Dimensions</dt><dd>{{ selectedAsset.width }}×{{ selectedAsset.height }}</dd></div>
                    <div><dt class="font-semibold">Seed</dt><dd>{{ selectedAsset.seed ?? '—' }}</dd></div>
                    <div><dt class="font-semibold">Generated</dt><dd>{{ selectedAsset.generated_at }}</dd></div>
                    <div class="col-span-2"><dt class="font-semibold">Prompt</dt><dd>{{ selectedAsset.prompt }}</dd></div>
                    <div v-if="selectedAsset.negative_prompt" class="col-span-2"><dt class="font-semibold">Negative prompt</dt><dd>{{ selectedAsset.negative_prompt }}</dd></div>
                    <div v-if="selectedAsset.steps" class="col-span-2"><dt class="font-semibold">Settings</dt><dd>steps {{ selectedAsset.steps }}, guidance {{ selectedAsset.guidance }}{{ selectedAsset.preset ? `, preset ${selectedAsset.preset}` : '' }}</dd></div>
                </dl>
                <div class="mt-4 flex justify-end gap-2">
                    <BaseButton variant="secondary" @click="reuseAsset(selectedAsset); selectedAsset = null">Reuse settings</BaseButton>
                    <a :href="selectedAsset.download_url" class="rounded px-3 py-1.5 text-sm ring-1 ring-gray-300 dark:ring-gray-600">Download</a>
                    <BaseButton variant="primary" @click="selectedAsset = null">Close</BaseButton>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
