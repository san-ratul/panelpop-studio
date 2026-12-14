<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import FieldError from '@/Components/Form/FieldError.vue';
import ModalDialog from '@/Components/ModalDialog.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import VoicePickerGrid from '@/Components/VoicePickerGrid.vue';
import { createRouteResolver } from '@/route.js';

/**
 * Voice selection + voice style preset selection + voice preview.
 *
 * - Full mode (default): renders a "Choose voice" entry point that opens the
 *   voice catalog inside a modal (or the compact voice/style selects for
 *   non-catalog providers) plus the preview button; the parent owns the
 *   submission payload (v-model:voice, v-model:style).
 * - Preview-only mode (`preview-only`): renders just the preview control,
 *   used on character cards to preview the SAVED voice + style (pass the
 *   saved values via the voice/style models).
 *
 * Voice catalog modes (full mode):
 * - `catalog-provider` = "elevenlabs": the compact synced-catalog card grid
 *   (search/filter/preview across the full provider library) shown inside a
 *   modal instead of inline.
 * - anything else: the provider's static voice groups as selects
 *   (OpenAI built-ins / Replicate MiniMax system voices).
 *
 * Character-level style instructions and speed are intentionally NOT part of
 * this component anymore: saving always derives instructions from the
 * selected style preset on the page side.
 */
const props = defineProps({
    projectId: {
        type: Number,
        required: true,
    },
    voiceGroups: {
        type: Array,
        default: () => [],
    },
    stylePresets: {
        type: Array,
        default: () => [],
    },
    defaultVoice: {
        type: String,
        default: '',
    },
    previewOnly: {
        type: Boolean,
        default: false,
    },
    /** Configured TTS provider — decides the voice selection UI. */
    catalogProvider: {
        type: String,
        default: '',
    },
    /** Resolved label for the SAVED voice (card summaries + unknown ids). */
    initialVoiceLabel: {
        type: String,
        default: '',
    },
    /** The user's LOCAL voices (cloned profiles + default narrator). */
    localVoices: {
        type: Array,
        default: () => [],
    },
    /** Whether local (VoxCPM2) synthesis is available on this machine. */
    localVoiceAvailable: {
        type: Boolean,
        default: false,
    },
});

const voice = defineModel('voice', {
    type: String,
    default: '',
});

/**
 * Explicit voice SOURCE per selection: 'voxcpm2' (local) or 'elevenlabs'
 * (paid cloud) — null = the configured default provider. The parent stores
 * it in voice_config.provider; the synthesis job resolves the provider
 * per selection instead of the global default.
 */
const voiceProvider = defineModel('provider', {
    type: String,
    default: null,
});

const style = defineModel('style', {
    type: String,
    default: 'natural',
});

/**
 * Speaking-speed multiplier stored on the character (voice_config.speed).
 * Local VoxCPM2 applies it as a pitch-preserving time stretch toward
 * (natural anchor × speed); cloud providers map it to their native speed
 * controls. The options come from the shared SPEED list.
 */
const speed = defineModel('speed', {
    type: [Number, String],
    default: 1.0,
});

const SPEED_OPTIONS = [
    { value: 0.9, label: 'Relaxed (0.9x)' },
    { value: 1.0, label: 'Normal (1.0x)' },
    { value: 1.1, label: 'Natural/Fast (1.1x)' },
    { value: 1.2, label: 'Fast (1.2x)' },
];

const page = usePage();

const route = createRouteResolver(page.props.routes);

const uid = useId();

const GENERIC_PREVIEW_ERROR = 'Voice preview failed — please try again.';

const usesCatalog = computed(() => props.catalogProvider === 'elevenlabs');

const selectedVoiceLabel = ref(props.initialVoiceLabel);

// Catalog grid lives inside a modal; opened via the "Choose voice" button,
// closed on backdrop/Escape/close button or after picking a voice.
const pickerOpen = ref(false);

function handleVoiceSelected(item) {
    selectedVoiceLabel.value = item.name;
    // Selection source → explicit synthesis provider (null = global default).
    voiceProvider.value = source.value === 'local' ? 'voxcpm2' : null;
    pickerOpen.value = false;
}

// Local voices are grouped by category (Male / Female / Child Boy / Child
// Girl) so a preset can be compared before it is assigned.
const localVoiceGroups = computed(() => {
    const groups = [
        { key: 'default', label: 'Default narrator' },
        { key: 'male', label: 'Adult Male' },
        { key: 'female', label: 'Adult Female' },
        { key: 'child-boy', label: 'Child Boy' },
        { key: 'child-girl', label: 'Child Girl' },
        { key: 'cloned', label: 'Your cloned voices' },
        { key: 'preset-profile', label: 'Your saved voices' },
        { key: 'other', label: 'Other local voices' },
    ];

    const byKey = new Map();

    for (const option of props.localVoices) {
        const key = option.group ?? option.kind ?? 'other';

        if (! byKey.has(key)) {
            byKey.set(key, []);
        }

        byKey.get(key).push(option);
    }

    return groups
        .filter((group) => byKey.has(group.key))
        .map((group) => ({ ...group, options: byKey.get(group.key) }));
});

// Source toggle inside the picker modal: paid cloud catalog (ElevenLabs)
// or local voices (VoxCPM2: default narrator + the user's cloned profiles).
const source = ref('catalog');

const localVoiceOptions = computed(() => {
    const options = props.localVoices.map((voice) => ({ ...voice }));

    return options;
});

function selectLocalVoice(option) {
    voice.value = option.value;
    voiceProvider.value = 'voxcpm2';
    selectedVoiceLabel.value = option.label;
    pickerOpen.value = false;
}

watch(voice, () => {
    // The grid's select event refreshes the label; a change coming from
    // elsewhere (reset) clears it back to the raw saved state.
    if (voice.value === '') {
        selectedVoiceLabel.value = '';
    }
});

const previewState = ref('idle');
const previewError = ref('');
const audioPlayer = ref(null);

let audioUrl = null;
let abortController = null;

const previewButtonLabel = computed(() => {
    if (previewState.value === 'loading') {
        return 'Generating preview…';
    }

    return previewState.value === 'playing' ? 'Stop preview' : 'Preview selected voice';
});

/** Stops playback and clears the streaming source. */
function releasePlayback() {
    const player = audioPlayer.value;

    if (player) {
        player.pause();
        player.removeAttribute('src');
        player.load();
    }

    audioUrl = null;

    previewState.value = 'idle';
}

function stopPlayback() {
    if (previewState.value === 'playing') {
        releasePlayback();
    }
}

function handlePlaybackEnded() {
    if (previewState.value === 'playing') {
        releasePlayback();
    }
}

async function startPreview() {
    if (previewState.value === 'loading') {
        return;
    }

    releasePlayback();
    previewError.value = '';
    previewState.value = 'loading';

    try {
        // Stream the preview through a direct GET URL: the <audio> element
        // handles buffering/decoding natively (no blob layer), the session
        // cookie authenticates, and identical selections are served from
        // the provider's content-addressed cache.
        const url = route('characters.preview-voice.stream', props.projectId);
        const query = new URLSearchParams({
            voice: voice.value ?? '',
            style: style.value === '' ? 'natural' : style.value,
            speed: String(speed.value ?? 1.0),
        });

        audioUrl = `${url}?${query.toString()}`;
        audioPlayer.value.src = audioUrl;
        await audioPlayer.value.play();

        previewState.value = 'playing';
    } catch (error) {
        previewState.value = 'idle';

        if (error?.name !== 'AbortError' && error?.name !== 'NotAllowedError') {
            previewError.value = GENERIC_PREVIEW_ERROR;
        } else if (error?.name === 'NotAllowedError') {
            previewError.value = 'The browser blocked audio playback — interact with the page and try again.';
        }
    }
}

// A changed voice, style or speed invalidates the current/running preview.
watch([style, speed], () => {
    if (abortController !== null) {
        abortController.abort();
        abortController = null;
    }

    releasePlayback();
    previewError.value = '';
});

onBeforeUnmount(() => {
    if (abortController !== null) {
        abortController.abort();
        abortController = null;
    }

    releasePlayback();
});
</script>

<template>
    <div>
        <div
            v-if="!previewOnly && usesCatalog"
            class="space-y-3"
        >
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <BaseButton
                    type="button"
                    variant="outline"
                    size="sm"
                    aria-haspopup="dialog"
                    :aria-expanded="pickerOpen ? 'true' : 'false'"
                    data-testid="voice-picker-open"
                    @click="pickerOpen = true"
                >
                    {{ voice === '' ? 'Choose a voice' : 'Change voice' }}
                </BaseButton>
                <p
                    v-if="voice !== ''"
                    class="text-xs text-gray-500"
                    data-testid="selected-voice-summary"
                >
                    Selected voice:
                    <span class="font-semibold text-gray-700">{{ selectedVoiceLabel !== '' ? selectedVoiceLabel : voice }}</span>
                </p>
                <p
                    v-else
                    class="text-xs text-gray-500"
                >
                    No voice selected — the provider default ({{ defaultVoice }}) is used.
                </p>
            </div>
            <ModalDialog
                v-if="pickerOpen"
                title="Choose a voice"
                max-width="max-w-5xl"
                @close="pickerOpen = false"
            >
                <div class="mb-3 flex gap-2">
                    <button
                        type="button"
                        :class="[
                            'rounded-full px-4 py-1.5 text-sm font-medium transition',
                            source === 'catalog'
                                ? 'bg-indigo-600 text-white'
                                : 'bg-gray-100 text-gray-700 hover:bg-gray-200',
                        ]"
                        @click="source = 'catalog'"
                    >
                        Paid cloud voices (ElevenLabs)
                    </button>
                    <button
                        type="button"
                        :class="[
                            'rounded-full px-4 py-1.5 text-sm font-medium transition',
                            source === 'local'
                                ? 'bg-emerald-600 text-white'
                                : 'bg-gray-100 text-gray-700 hover:bg-gray-200',
                        ]"
                        @click="source = 'local'"
                    >
                        Local voices (VoxCPM2 — free)
                    </button>
                </div>

                <VoicePickerGrid
                    v-if="source === 'catalog'"
                    v-model="voice"
                    @select="handleVoiceSelected"
                />

                <div v-else class="space-y-2">
                    <p
                        v-if="!localVoiceAvailable"
                        class="rounded bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-900/20 dark:text-amber-200"
                    >
                        Local VoxCPM2 synthesis is available but the local service must be running when voices are generated
                        (see Settings → Local AI service health). Selecting a local voice stores it per character —
                        synthesis resolves the local provider for that character.
                    </p>
                    <p
                        v-if="localVoiceOptions.length === 0"
                        class="text-sm text-gray-500"
                    >
                        No local voices yet. Create cloned voices in the Voice Studio (Voice Studio → Create Voice),
                        or use the built-in default narrator below.
                    </p>
                    <div
                        v-for="group in localVoiceGroups"
                        :key="group.key"
                    >
                        <p class="mt-2 mb-1 text-xs font-semibold uppercase tracking-wide text-gray-400">
                            {{ group.label }}
                        </p>
                        <ul class="grid gap-2 md:grid-cols-2">
                            <li
                                v-for="option in group.options"
                                :key="option.value"
                            >
                                <button
                                    type="button"
                                    :class="[
                                        'flex w-full items-center justify-between rounded-lg border px-3 py-2 text-left text-sm transition',
                                        voice === option.value && voiceProvider === 'voxcpm2'
                                            ? 'border-emerald-600 bg-emerald-50'
                                            : 'border-gray-200 bg-white hover:bg-gray-50',
                                    ]"
                                    @click="selectLocalVoice(option)"
                                >
                                    <span class="font-medium text-gray-800">{{ option.label }}</span>
                                    <span
                                        v-if="voice === option.value && voiceProvider === 'voxcpm2'"
                                        class="text-xs font-semibold text-emerald-700"
                                    >Selected</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
            </ModalDialog>
            <div class="grid gap-3 sm:grid-cols-2">
                <SelectInput
                    :id="`${uid}-style`"
                    v-model="style"
                    label="Voice style"
                    :description="catalogProvider === 'elevenlabs'
                        ? 'Delivery presets are recorded on the character; the ElevenLabs voice itself carries the performance — preview to confirm.'
                        : ''"
                >
                    <option
                        v-for="preset in stylePresets"
                        :key="preset.value"
                        :value="preset.value"
                    >
                        {{ preset.label }}
                    </option>
                    <option
                        v-if="style === 'custom'"
                        value="custom"
                    >
                        Custom (saved instructions kept)
                    </option>
                </SelectInput>
                <SelectInput
                    :id="`${uid}-speed`"
                    v-model="speed"
                    label="Speaking speed"
                    description="Local voices stretch toward the target pace with pitch preserved; cloud providers map it to their native speed control."
                >
                    <option
                        v-for="option in SPEED_OPTIONS"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </SelectInput>
            </div>
        </div>
        <div
            v-if="!previewOnly && !usesCatalog"
            class="grid gap-3 sm:grid-cols-2"
        >
            <SelectInput
                :id="`${uid}-voice`"
                v-model="voice"
                label="Voice"
            >
                <option value="">
                    Provider default ({{ defaultVoice }})
                </option>
                <optgroup
                    v-for="group in voiceGroups"
                    :key="group.label"
                    :label="group.label"
                >
                    <option
                        v-for="option in group.options"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </optgroup>
            </SelectInput>
            <SelectInput
                :id="`${uid}-style`"
                v-model="style"
                label="Voice style"
            >
                <option
                    v-for="preset in stylePresets"
                    :key="preset.value"
                    :value="preset.value"
                >
                    {{ preset.label }}
                </option>
                <option
                    v-if="style === 'custom'"
                    value="custom"
                >
                    Custom (saved instructions kept)
                </option>
            </SelectInput>
            <SelectInput
                :id="`${uid}-speed`"
                v-model="speed"
                label="Speaking speed"
            >
                <option
                    v-for="option in SPEED_OPTIONS"
                    :key="option.value"
                    :value="option.value"
                >
                    {{ option.label }}
                </option>
            </SelectInput>
        </div>
        <div
            class="flex flex-wrap items-center gap-x-3 gap-y-1"
            :class="previewOnly ? '' : 'mt-3'"
        >
            <BaseButton
                type="button"
                variant="outline"
                size="sm"
                :disabled="previewState === 'loading'"
                :aria-busy="previewState === 'loading' ? 'true' : undefined"
                @click="previewState === 'playing' ? stopPlayback() : startPreview()"
            >
                {{ previewButtonLabel }}
            </BaseButton>
            <FieldError
                class="mt-0!"
                :error="previewError"
            />
        </div>
        <audio
            ref="audioPlayer"
            class="hidden"
            @ended="handlePlaybackEnded"
        />
    </div>
</template>
