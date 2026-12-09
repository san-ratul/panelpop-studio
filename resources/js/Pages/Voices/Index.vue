<script setup>
import { usePage, useForm, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import SearchInput from '@/Components/Form/SearchInput.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import { createRouteResolver } from '@/route.js';

const props = defineProps({
    authUser: {
        type: Object,
        default: null,
    },
    voices: {
        type: Object,
        required: true,
    },
    filters: {
        type: Object,
        default: () => ({ q: '', gender: '', category: '', use_case: '', language: '' }),
    },
    facetGenders: {
        type: Array,
        default: () => [],
    },
    facetCategories: {
        type: Array,
        default: () => [],
    },
    facetUseCases: {
        type: Array,
        default: () => [],
    },
    facetLanguages: {
        type: Array,
        default: () => [],
    },
    totalVoices: {
        type: Number,
        default: 0,
    },
    lastSyncedAt: {
        type: String,
        default: null,
    },
    providerConfigured: {
        type: Boolean,
        default: false,
    },
    ttsProvider: {
        type: String,
        default: '',
    },
});

const page = usePage();

const route = createRouteResolver(page.props.routes);

const searchForm = useForm({
    q: props.filters.q ?? '',
    gender: props.filters.gender ?? '',
    category: props.filters.category ?? '',
    use_case: props.filters.use_case ?? '',
    language: props.filters.language ?? '',
});

const lastSyncedLabel = computed(() => {
    if (!props.lastSyncedAt) {
        return null;
    }

    return new Date(props.lastSyncedAt).toLocaleString();
});

function applyFilters() {
    searchForm.get(route('voices.index'), {
        preserveScroll: true,
        preserveState: true,
    });
}

function clearFilters() {
    searchForm.q = '';
    searchForm.gender = '';
    searchForm.category = '';
    searchForm.use_case = '';
    searchForm.language = '';
    applyFilters();
}

function hasActiveFilters() {
    return Boolean(searchForm.q || searchForm.gender || searchForm.category || searchForm.use_case || searchForm.language);
}

// --- chunked provider sync ------------------------------------------------
// POST /voices/sync (account voices + shared page 1), then walk
// POST /voices/sync/page until has_more=false — one bounded request at a
// time, with live progress instead of one giant HTTP call.

const syncRunning = ref(false);
const syncError = ref('');
const syncProgress = ref({ synced: 0, stored: 0, providerTotal: null });

const syncPercent = computed(() => {
    if (syncProgress.value.providerTotal === null || syncProgress.value.providerTotal === 0) {
        return null;
    }

    const percent = Math.round((syncProgress.value.stored / syncProgress.value.providerTotal) * 100);

    return Math.min(100, percent);
});

function readCsrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function postJson(url, body) {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': readCsrfToken(),
        },
        body: JSON.stringify(body ?? {}),
    });

    const payload = await response.json().catch(() => null);

    if (! response.ok) {
        throw new Error(payload?.message ?? `Sync failed (HTTP ${response.status}).`);
    }

    return payload;
}

function stopSync() {
    syncRunning.value = false;
}

async function syncLibrary() {
    if (syncRunning.value) {
        stopSync();
        return;
    }

    syncRunning.value = true;
    syncError.value = '';
    syncProgress.value = { synced: 0, stored: props.totalVoices, providerTotal: null };

    try {
        const first = await postJson(route('voices.sync'));
        syncProgress.value = {
            synced: first.synced,
            stored: first.stored_voices,
            providerTotal: first.provider_total,
        };

        let nextPage = 2;

        while (first.has_more && nextPage <= 1000) {
            if (! syncRunning.value) {
                break;
            }

            const step = await postJson(route('voices.sync-page'), { page: nextPage });

            syncProgress.value = {
                synced: syncProgress.value.synced + step.synced,
                stored: step.stored_voices,
                providerTotal: step.provider_total ?? syncProgress.value.providerTotal,
            };

            if (! step.has_more) {
                break;
            }

            nextPage += 1;
        }
    } catch (caught) {
        syncError.value = caught?.message ?? 'Voice library sync failed.';
    } finally {
        syncRunning.value = false;
        router.reload({ only: ['voices', 'totalVoices', 'lastSyncedAt', 'facetGenders', 'facetCategories', 'facetUseCases', 'facetLanguages'] });
    }
}

// --- preview --------------------------------------------------------------

const currentlyPreviewing = ref(null);
const previewAudio = ref(null);
const previewFailed = ref(false);

function stopPreview() {
    if (previewAudio.value) {
        previewAudio.value.pause();
        previewAudio.value = null;
    }
    currentlyPreviewing.value = null;
}

function togglePreview(voice) {
    if (currentlyPreviewing.value === voice.id) {
        stopPreview();
        return;
    }

    stopPreview();
    previewFailed.value = false;
    currentlyPreviewing.value = voice.id;

    previewAudio.value = new Audio(route('voices.preview', voice.id));
    previewAudio.value.onended = () => {
        currentlyPreviewing.value = null;
    };
    previewAudio.value.onerror = () => {
        currentlyPreviewing.value = null;
        previewFailed.value = true;
    };
    previewAudio.value.play().catch(() => {
        currentlyPreviewing.value = null;
        previewFailed.value = true;
    });
}

onBeforeUnmount(stopPreview);

// --- windowed pagination ---------------------------------------------------

const pageWindow = computed(() => {
    const current = props.voices.current_page;
    const last = props.voices.last_page;
    const windowStart = Math.max(1, Math.min(current - 2, last - 4));
    const windowEnd = Math.min(last, windowStart + 4);
    const pages = [];

    for (let n = windowStart; n <= windowEnd; n++) {
        pages.push(n);
    }

    return { pages, showStartEllipsis: windowStart > 2, showEndEllipsis: windowEnd < last - 1 };
});

function goToPage(pageNumber) {
    router.get(route('voices.index'), {
        q: searchForm.q || undefined,
        gender: searchForm.gender || undefined,
        category: searchForm.category || undefined,
        use_case: searchForm.use_case || undefined,
        language: searchForm.language || undefined,
        page: pageNumber > 1 ? pageNumber : undefined,
    }, {
        preserveScroll: true,
    });
}

function metaLine(voice) {
    return [voice.gender, voice.age, voice.accent]
        .filter((part) => Boolean(part))
        .map((part) => String(part).replaceAll('_', ' '))
        .join(' · ');
}
</script>

<template>
    <AppLayout>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight text-gray-900">Voice library</h1>
                <p class="mt-1 text-sm text-gray-600">
                    Voices synced from the ElevenLabs provider catalog
                    <template v-if="totalVoices > 0"> — {{ totalVoices.toLocaleString() }} in the local cache</template>
                    <template v-if="lastSyncedLabel">, last synced {{ lastSyncedLabel }}</template>.
                </p>
            </div>
            <BaseButton
                :variant="syncRunning ? 'secondary' : 'primary'"
                :data-testid="syncRunning ? 'sync-running' : 'sync-voices'"
                @click="syncLibrary"
            >
                {{ syncRunning ? 'Stop sync' : 'Sync library from ElevenLabs' }}
            </BaseButton>
        </div>

        <div
            v-if="!providerConfigured"
            class="mb-6 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800"
            data-testid="provider-not-configured"
        >
            The ElevenLabs provider is not configured yet. Set the TTS provider to ElevenLabs in
            <span class="font-medium">Settings → AI Providers</span> (or via
            <code class="rounded bg-amber-100 px-1">TTS_PROVIDER=elevenlabs</code> + API key), then sync the library.
        </div>

        <div
            v-if="syncRunning"
            class="mb-6 rounded-xl border border-indigo-200 bg-indigo-50 p-4"
            data-testid="sync-progress"
            role="status"
        >
            <div class="flex items-center justify-between gap-3 text-sm text-indigo-800">
                <span>Syncing the provider catalog — account voices + shared library, 100 voices per request…</span>
                <span class="font-semibold tabular-nums">
                    {{ syncProgress.stored.toLocaleString() }}<template v-if="syncProgress.providerTotal"> / ~{{ syncProgress.providerTotal.toLocaleString() }}</template>
                </span>
            </div>
            <div
                v-if="syncPercent !== null"
                class="mt-2 h-1.5 overflow-hidden rounded-full bg-indigo-100"
            >
                <div
                    class="h-full rounded-full bg-indigo-600 transition-all"
                    :style="{ width: syncPercent + '%' }"
                />
            </div>
            <p class="mt-2 text-xs text-indigo-600">
                You can stop anytime — already-synced voices stay usable and re-syncing never duplicates them.
            </p>
        </div>

        <div
            v-if="syncError"
            class="mb-6 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700"
            role="alert"
        >
            {{ syncError }}
        </div>

        <div class="mb-6 rounded-xl border border-gray-200 bg-white p-4">
            <form
                class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5"
                @submit.prevent="applyFilters"
            >
                <SearchInput
                    id="voice-search"
                    v-model="searchForm.q"
                    label="Search"
                    placeholder="Name, description or accent…"
                    data-testid="voice-search"
                />
                <SelectInput
                    id="voice-gender"
                    v-model="searchForm.gender"
                    label="Gender"
                >
                    <option value="">Any</option>
                    <option
                        v-for="value in facetGenders"
                        :key="value"
                        :value="value"
                    >
                        {{ value.replaceAll('_', ' ') }}
                    </option>
                </SelectInput>
                <SelectInput
                    id="voice-language"
                    v-model="searchForm.language"
                    label="Language"
                >
                    <option value="">Any</option>
                    <option
                        v-for="value in facetLanguages"
                        :key="value"
                        :value="value"
                    >
                        {{ value }}
                    </option>
                </SelectInput>
                <SelectInput
                    id="voice-category"
                    v-model="searchForm.category"
                    label="Category"
                >
                    <option value="">Any</option>
                    <option
                        v-for="value in facetCategories"
                        :key="value"
                        :value="value"
                    >
                        {{ value }}
                    </option>
                </SelectInput>
                <SelectInput
                    id="voice-use-case"
                    v-model="searchForm.use_case"
                    label="Use case"
                >
                    <option value="">Any</option>
                    <option
                        v-for="value in facetUseCases"
                        :key="value"
                        :value="value"
                    >
                        {{ value.replaceAll('_', ' ') }}
                    </option>
                </SelectInput>
                <div class="flex items-end gap-2 sm:col-span-2 xl:col-span-5">
                    <BaseButton
                        variant="primary"
                        type="submit"
                    >
                        Filter
                    </BaseButton>
                    <BaseButton
                        v-if="hasActiveFilters()"
                        variant="secondary"
                        type="button"
                        @click="clearFilters"
                    >
                        Clear
                    </BaseButton>
                </div>
            </form>
        </div>

        <div
            v-if="voices.data.length === 0"
            class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center"
        >
            <p class="text-sm font-medium text-gray-900">No voices in the library yet</p>
            <p class="mt-1 text-sm text-gray-600">
                <template v-if="hasActiveFilters()">No voices match the current filters.</template>
                <template v-else-if="!providerConfigured">Configure the ElevenLabs provider, then sync the library.</template>
                <template v-else>Sync the library to load the provider's voice catalog (account voices + shared library).</template>
            </p>
        </div>

        <template v-else>
            <div
                class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3"
                data-testid="voice-grid"
            >
                <article
                    v-for="voice in voices.data"
                    :key="voice.id"
                    class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 shadow-xs"
                >
                    <button
                        type="button"
                        class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-gray-200 text-gray-600 transition hover:border-indigo-300 hover:text-indigo-600 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                        :class="currentlyPreviewing === voice.id ? 'border-indigo-400 bg-indigo-50 text-indigo-700' : ''"
                        :disabled="!voice.has_preview"
                        :aria-label="currentlyPreviewing === voice.id
                            ? `Stop preview of ${voice.name}`
                            : `Preview ${voice.name}`"
                        :title="voice.has_preview ? 'Preview sample' : 'No sample audio available'"
                        :data-testid="`voice-play-${voice.voice_id}`"
                        @click="togglePreview(voice)"
                    >
                        <svg
                            v-if="currentlyPreviewing === voice.id"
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
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-1.5">
                            <h2 class="truncate text-sm font-semibold text-gray-900">{{ voice.name }}</h2>
                            <span
                                v-if="voice.source === 'account'"
                                class="shrink-0 rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700"
                                title="In this account's own voice list — always usable"
                            >
                                Account
                            </span>
                            <span
                                v-else-if="voice.free_users_allowed === false"
                                class="shrink-0 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700"
                                title="The provider flags this voice as restricted for free tiers — verify with a preview"
                            >
                                Paid tier
                            </span>
                        </div>
                        <p class="mt-0.5 truncate text-xs text-gray-500">
                            {{ metaLine(voice) || voice.category || 'Voice' }}
                            <span
                                v-if="voice.language"
                                class="ml-1 rounded bg-gray-100 px-1 py-0.5 text-[10px] font-medium uppercase text-gray-600"
                            >{{ voice.language }}</span>
                        </p>
                    </div>
                </article>
            </div>

            <nav
                v-if="voices.last_page > 1"
                class="mt-6 flex items-center justify-center gap-1"
                aria-label="Voice library pages"
            >
                <button
                    type="button"
                    class="rounded-lg px-3 py-1.5 text-sm font-medium ring-1 ring-gray-200 bg-white text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-40"
                    :disabled="voices.current_page <= 1"
                    @click="goToPage(voices.current_page - 1)"
                >
                    Previous
                </button>
                <span
                    v-if="pageWindow.showStartEllipsis"
                    class="px-1 text-gray-400"
                    aria-hidden="true"
                >…</span>
                <button
                    v-for="pageNumber in pageWindow.pages"
                    :key="pageNumber"
                    type="button"
                    class="rounded-lg px-3 py-1.5 text-sm font-medium"
                    :class="pageNumber === voices.current_page
                        ? 'bg-indigo-600 text-white'
                        : 'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50'"
                    :aria-current="pageNumber === voices.current_page ? 'page' : undefined"
                    @click="goToPage(pageNumber)"
                >
                    {{ pageNumber }}
                </button>
                <span
                    v-if="pageWindow.showEndEllipsis"
                    class="px-1 text-gray-400"
                    aria-hidden="true"
                >…</span>
                <button
                    type="button"
                    class="rounded-lg px-3 py-1.5 text-sm font-medium ring-1 ring-gray-200 bg-white text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-40"
                    :disabled="voices.current_page >= voices.last_page"
                    @click="goToPage(voices.current_page + 1)"
                >
                    Next
                </button>
            </nav>
        </template>
    </AppLayout>
</template>
