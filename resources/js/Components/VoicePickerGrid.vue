<script setup>
import { onBeforeUnmount, reactive, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import SearchInput from '@/Components/Form/SearchInput.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import { createRouteResolver } from '@/route.js';

/**
 * Compact provider-voice picker grid (ElevenLabs synced catalog):
 * debounced server-side search + filters, incremental "Load more",
 * per-card audio preview and a clear selected state. Selection is
 * keyboard-accessible (radio pattern) and emits the voice_id value the
 * rest of the pipeline stores in voice_config.voice.
 */
const props = defineProps({
    modelValue: {
        type: String,
        default: '',
    },
    perPage: {
        type: Number,
        default: 24,
    },
});

const emit = defineEmits(['update:modelValue', 'select']);

const page = usePage();

const route = createRouteResolver(page.props.routes);

const items = ref([]);
const facets = ref({ genders: [], languages: [], use_cases: [] });
const storedVoices = ref(0);
const total = ref(0);
const lastPage = ref(1);
const loadedPages = ref(0);
const loading = ref(true);
const loadingMore = ref(false);
const error = ref('');

const filters = reactive({ q: '', gender: '', language: '', use_case: '' });

const previewingId = ref(null);
const previewLoadingId = ref(null);
const previewError = ref('');

let audio = null;
let abortController = null;
let searchTimer = null;
let previewAbort = null;

function queryString(nextPage) {
    const params = new URLSearchParams();

    if (filters.q.trim() !== '') {
        params.set('q', filters.q.trim());
    }
    if (filters.gender !== '') {
        params.set('gender', filters.gender);
    }
    if (filters.language !== '') {
        params.set('language', filters.language);
    }
    if (filters.use_case !== '') {
        params.set('use_case', filters.use_case);
    }

    params.set('page', String(nextPage));
    params.set('per_page', String(props.perPage));

    return `${route('voices.search')}?${params.toString()}`;
}

async function fetchPage(nextPage, { append = false } = {}) {
    if (abortController !== null) {
        abortController.abort();
    }

    const controller = new AbortController();
    abortController = controller;

    if (append) {
        loadingMore.value = true;
    } else {
        loading.value = true;
        error.value = '';
    }

    try {
        const response = await fetch(queryString(nextPage), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        });

        if (! response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const payload = await response.json();

        if (abortController !== controller) {
            return;
        }

        items.value = append
            ? [...items.value, ...payload.data]
            : payload.data;
        facets.value = payload.facets ?? facets.value;
        storedVoices.value = payload.stored_voices ?? 0;
        total.value = payload.total ?? 0;
        lastPage.value = payload.last_page ?? 1;
        loadedPages.value = nextPage;
        error.value = '';
    } catch (caught) {
        if (controller.signal.aborted || abortController !== controller) {
            return;
        }

        error.value = 'Could not load the voice catalog — check your connection and try again.';
    } finally {
        if (abortController === controller) {
            abortController = null;
            loading.value = false;
            loadingMore.value = false;
        }
    }
}

function fetchFirst() {
    fetchPage(1);
}

watch(() => filters.q, () => {
    if (searchTimer !== null) {
        clearTimeout(searchTimer);
    }

    searchTimer = setTimeout(fetchFirst, 300);
});

watch(
    () => [filters.gender, filters.language, filters.use_case],
    fetchFirst,
);

fetchFirst();

// --- selection -----------------------------------------------------------

function select(voice) {
    emit('update:modelValue', voice.voice_id);
    emit('select', voice);
}

// --- preview -------------------------------------------------------------

function stopPreview() {
    if (previewAbort !== null) {
        previewAbort.abort();
        previewAbort = null;
    }

    if (audio) {
        audio.pause();
        audio.removeAttribute('src');
        audio.load();
        audio = null;
    }

    previewingId.value = null;
    previewLoadingId.value = null;
}

async function togglePreview(voice) {
    if (previewingId.value === voice.voice_id) {
        stopPreview();
        return;
    }

    stopPreview();
    previewError.value = '';
    previewLoadingId.value = voice.voice_id;

    const controller = new AbortController();
    previewAbort = controller;

    try {
        // The preview route binds the local cache row id, not the provider
        // voice_id.
        const response = await fetch(route('voices.preview', voice.id), {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        });

        if (! response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const blob = await response.blob();
        const url = URL.createObjectURL(blob);
        const player = new Audio(url);

        player.onended = () => stopPreview();
        player.onerror = () => {
            URL.revokeObjectURL(url);
            stopPreview();
        };

        audio = player;
        await player.play();

        if (previewAbort === controller) {
            previewLoadingId.value = null;
            previewingId.value = voice.voice_id;
        } else {
            URL.revokeObjectURL(url);
        }
    } catch (caught) {
        if (controller.signal.aborted || previewAbort !== controller) {
            return;
        }

        previewLoadingId.value = null;
        previewError.value = voice.has_preview
            ? 'This preview could not be played right now.'
            : 'The provider has no sample audio for this voice.';
    }
}

onBeforeUnmount(() => {
    if (searchTimer !== null) {
        clearTimeout(searchTimer);
    }

    if (abortController !== null) {
        abortController.abort();
    }

    stopPreview();
});

function metaLine(voice) {
    return [voice.gender, voice.age, voice.accent]
        .filter((part) => Boolean(part))
        .map((part) => String(part).replaceAll('_', ' '))
        .join(' · ');
}
</script>

<template>
    <div>
        <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
            <SearchInput
                v-model="filters.q"
                label="Search"
                placeholder="Name, description or accent…"
                data-testid="voice-picker-search"
            />
            <SelectInput
                v-model="filters.gender"
                label="Gender"
            >
                <option value="">Any</option>
                <option
                    v-for="value in facets.genders"
                    :key="value"
                    :value="value"
                >
                    {{ value.replaceAll('_', ' ') }}
                </option>
            </SelectInput>
            <SelectInput
                v-model="filters.language"
                label="Language"
            >
                <option value="">Any</option>
                <option
                    v-for="value in facets.languages"
                    :key="value"
                    :value="value"
                >
                    {{ value }}
                </option>
            </SelectInput>
            <SelectInput
                v-model="filters.use_case"
                label="Use case"
            >
                <option value="">Any</option>
                <option
                    v-for="value in facets.use_cases"
                    :key="value"
                    :value="value"
                >
                    {{ value.replaceAll('_', ' ') }}
                </option>
            </SelectInput>
        </div>

        <p
            class="mt-2 text-xs text-gray-500"
            data-testid="voice-picker-count"
        >
            <template v-if="total > 0">
                {{ total.toLocaleString() }} matching voices
                <template v-if="storedVoices > total"> · {{ storedVoices.toLocaleString() }} in library</template>
            </template>
            <template v-else-if="! loading">No voices in the synced library yet — run a sync from the Voice library page.</template>
        </p>

        <p
            v-if="error"
            class="mt-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"
            role="alert"
        >
            {{ error }}
            <button
                type="button"
                class="ml-1 font-semibold underline"
                @click="fetchFirst()"
            >
                Retry
            </button>
        </p>

        <p
            v-if="previewError"
            class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
            role="status"
        >
            {{ previewError }}
        </p>

        <div
            v-if="loading"
            class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3"
            aria-hidden="true"
        >
            <div
                v-for="n in 9"
                :key="n"
                class="h-[62px] animate-pulse rounded-xl border border-gray-200 bg-gray-100"
            />
        </div>

        <div
            v-else-if="items.length === 0 && ! error"
            class="mt-3 rounded-xl border border-dashed border-gray-300 bg-white p-8 text-center text-sm text-gray-600"
        >
            <template v-if="total === 0 && storedVoices === 0">No voices synced yet.</template>
            <template v-else>No voices match these filters.</template>
        </div>

        <div
            v-else
            role="radiogroup"
            aria-label="Voices"
            class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3"
            data-testid="voice-picker-grid"
        >
            <div
                v-for="voice in items"
                :key="voice.voice_id"
                class="flex items-center gap-2 rounded-xl border bg-white p-2.5 transition"
                :class="modelValue === voice.voice_id
                    ? 'border-indigo-500 ring-2 ring-indigo-500/25 bg-indigo-50/40'
                    : 'border-gray-200 hover:border-gray-300'"
                :data-testid="`voice-card-${voice.voice_id}`"
            >
                <button
                    type="button"
                    role="radio"
                    :aria-checked="modelValue === voice.voice_id ? 'true' : 'false'"
                    class="min-w-0 flex-1 cursor-pointer rounded-lg text-left focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                    :title="voice.description ? voice.description.replaceAll('\n', ' ') : voice.name"
                    @click="select(voice)"
                >
                    <span class="flex items-center gap-1.5">
                        <span class="truncate text-sm font-semibold text-gray-900">{{ voice.name }}</span>
                        <svg
                            v-if="modelValue === voice.voice_id"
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
                        <span
                            v-if="voice.source === 'account'"
                            class="shrink-0 rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700"
                            title="In this account's own voice list — always usable"
                        >
                            Account
                        </span>
                        <span
                            v-else-if="! voice.free_users_allowed"
                            class="shrink-0 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700"
                            title="The provider flags this voice as restricted for free tiers — verify with a preview"
                        >
                            Paid tier
                        </span>
                    </span>
                    <span class="mt-0.5 flex items-center gap-1.5 text-xs text-gray-500">
                        <span class="truncate">{{ metaLine(voice) || voice.category || 'Voice' }}</span>
                        <span
                            v-if="voice.language"
                            class="shrink-0 rounded bg-gray-100 px-1 py-0.5 text-[10px] font-medium uppercase text-gray-600"
                        >
                            {{ voice.language }}
                        </span>
                    </span>
                </button>
                <button
                    type="button"
                    class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-gray-200 text-gray-600 transition hover:border-indigo-300 hover:text-indigo-600 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                    :class="previewingId === voice.voice_id ? 'border-indigo-400 bg-indigo-50 text-indigo-700' : ''"
                    :aria-label="previewingId === voice.voice_id
                        ? `Stop preview of ${voice.name}`
                        : `Preview ${voice.name}`"
                    :aria-busy="previewLoadingId === voice.voice_id ? 'true' : undefined"
                    :data-testid="`voice-preview-${voice.voice_id}`"
                    @click="togglePreview(voice)"
                >
                    <svg
                        v-if="previewLoadingId === voice.voice_id"
                        xmlns="http://www.w3.org/2000/svg"
                        fill="none"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        class="h-4 w-4 animate-spin text-indigo-500"
                    >
                        <circle
                            cx="12"
                            cy="12"
                            r="10"
                            stroke="currentColor"
                            stroke-width="4"
                            class="opacity-25"
                        />
                        <path
                            fill="currentColor"
                            class="opacity-75"
                            d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"
                        />
                    </svg>
                    <svg
                        v-else-if="previewingId === voice.voice_id"
                        xmlns="http://www.w3.org/2000/svg"
                        viewBox="0 0 24 24"
                        fill="currentColor"
                        aria-hidden="true"
                        class="h-4 w-4"
                    >
                        <path
                            fill-rule="evenodd"
                            d="M6.75 5.25a.75.75 0 0 1 .75-.75H9a.75.75 0 0 1 .75.75v13.5a.75.75 0 0 1-.75.75H7.5a.75.75 0 0 1-.75-.75V5.25Zm7.5 0A.75.75 0 0 1 15 4.5h1.5a.75.75 0 0 1 .75.75v13.5a.75.75 0 0 1-.75.75H15a.75.75 0 0 1-.75-.75V5.25Z"
                            clip-rule="evenodd"
                        />
                    </svg>
                    <svg
                        v-else
                        xmlns="http://www.w3.org/2000/svg"
                        viewBox="0 0 24 24"
                        fill="currentColor"
                        aria-hidden="true"
                        class="h-4 w-4"
                    >
                        <path d="M4.5 5.653c0-1.427 1.529-2.33 2.779-1.643l11.54 6.347c1.295.712 1.295 2.573 0 3.286L7.28 19.99c-1.25.687-2.779-.217-2.779-1.643V5.653Z" />
                    </svg>
                </button>
            </div>
        </div>

        <div
            v-if="! loading && items.length > 0 && loadedPages < lastPage"
            class="mt-3 flex justify-center"
        >
            <button
                type="button"
                class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-xs hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="loadingMore"
                data-testid="voice-picker-load-more"
                @click="fetchPage(loadedPages + 1, { append: true })"
            >
                {{ loadingMore ? 'Loading…' : 'Load more voices' }}
            </button>
        </div>
    </div>
</template>
