<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BaseButton from '@/Components/Form/BaseButton.vue';
import SelectInput from '@/Components/Form/SelectInput.vue';
import TextArea from '@/Components/Form/TextArea.vue';
import TextInput from '@/Components/Form/TextInput.vue';

const props = defineProps({
    authUser: { type: Object, default: null },
    project: { type: Object, required: true },
    video: { type: Object, required: true },
    timeline: { type: Object, required: true },
    media: { type: Array, default: () => [] },
    exportJobs: { type: Array, default: () => [] },
    exportActive: { type: Boolean, default: false },
    exportedAsset: { type: Object, default: null },
});

const TRACK_LABELS = {
    video: 'Video',
    dialogue: 'Dialogue',
    narration: 'Narration',
    music: 'Music',
    sfx: 'SFX',
    subtitle: 'Subtitles',
};

const TRACK_COLORS = {
    video: 'bg-sky-100 border-sky-300 text-sky-900',
    dialogue: 'bg-emerald-100 border-emerald-300 text-emerald-900',
    narration: 'bg-teal-100 border-teal-300 text-teal-900',
    music: 'bg-violet-100 border-violet-300 text-violet-900',
    sfx: 'bg-amber-100 border-amber-300 text-amber-900',
    subtitle: 'bg-gray-100 border-gray-300 text-gray-700',
};

const mediaById = computed(() => {
    const map = {};
    props.media.forEach((item) => { map[item.id] = item; });
    return map;
});

// ---------------------------------------------------------------- state

const timeline = ref(JSON.parse(JSON.stringify(props.timeline.data)));
const savedVersion = ref(props.timeline.version);
const dirty = ref(false);
const saving = ref(false);
const saveError = ref('');
const conflict = ref(false);
const pxPerSecond = ref(60);
const playhead = ref(0.0);
const playing = ref(false);
const selectedClipId = ref(null);
const dragState = ref(null);
const snapEnabled = ref(true);

const totalDuration = computed(() => {
    let end = 0;
    timeline.value.clips.forEach((clip) => { end = Math.max(end, clip.start + clip.duration); });
    return Math.max(10, Math.ceil(end + 2));
});

const timelineWidth = computed(() => totalDuration.value * pxPerSecond.value);

const visibleTracks = computed(() =>
    [...timeline.value.tracks].sort((a, b) => a.order - b.order).filter((t) => !t.hidden),
);

const selectedClip = computed(() => timeline.value.clips.find((c) => c.id === selectedClipId.value) ?? null);

// ----------------------------------------------------------- undo/redo

const undoStack = [];
const redoStack = [];
const historyMeta = ref({ undo: 0, redo: 0 });

function snapshot() {
    undoStack.push(JSON.stringify(timeline.value));
    if (undoStack.length > 50) undoStack.shift();
    redoStack.length = 0;
    historyMeta.value = { undo: undoStack.length, redo: redoStack.length };
    dirty.value = true;
}

function undo() {
    if (!undoStack.length) return;
    redoStack.push(JSON.stringify(timeline.value));
    timeline.value = JSON.parse(undoStack.pop());
    historyMeta.value = { undo: undoStack.length, redo: redoStack.length };
    dirty.value = true;
    save();
}

function redo() {
    if (!redoStack.length) return;
    undoStack.push(JSON.stringify(timeline.value));
    timeline.value = JSON.parse(redoStack.pop());
    historyMeta.value = { undo: undoStack.length, redo: redoStack.length };
    dirty.value = true;
    save();
}

// ---------------------------------------------------------------- save

let saveTimer = null;

function scheduleSave() {
    if (saveTimer) clearTimeout(saveTimer);
    saveTimer = setTimeout(() => save(), 1200);
}

async function save() {
    if (saveTimer) { clearTimeout(saveTimer); saveTimer = null; }
    saving.value = true;
    saveError.value = '';
    conflict.value = false;

    try {
        const response = await fetch(route('editor.timeline.update', [props.project.id, props.video.id]), {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ data: timeline.value, version: savedVersion.value }),
        });

        if (response.status === 409) {
            conflict.value = true;
            saveError.value = 'The timeline changed elsewhere while you were editing.';
            return;
        }

        if (!response.ok) {
            saveError.value = 'Saving failed. Retry.';
            return;
        }

        const payload = await response.json();
        savedVersion.value = payload.version ?? savedVersion.value + 1;
        dirty.value = false;
    } catch {
        saveError.value = 'Saving failed (network error). Retry.';
    } finally {
        saving.value = false;
    }
}

function reloadTimeline() {
    router.reload({ only: ['timeline'], preserveScroll: true });
}

watch(() => props.timeline, (value) => {
    if (!dirty.value) {
        timeline.value = JSON.parse(JSON.stringify(value.data));
        savedVersion.value = value.version;
    }
});

// Conflict responses surface through the fetch-based save(); no global
// Inertia hook needed.

// ------------------------------------------------------------ clip ops

function clipsOnTrack(trackId) {
    return timeline.value.clips
        .filter((c) => c.trackId === trackId)
        .sort((a, b) => a.start - b.start);
}

function clipStyle(clip) {
    return {
        left: `${clip.start * pxPerSecond.value}px`,
        width: `${Math.max(8, clip.duration * pxPerSecond.value)}px`,
    };
}

function selectClip(clip) {
    selectedClipId.value = clip.id;
}

function uid(prefix) {
    return `${prefix}${Math.random().toString(36).slice(2, 10)}${Date.now().toString(36).slice(-4)}`;
}

function addMediaToTrack(media, trackType) {
    const track = timeline.value.tracks.find((t) => t.type === trackType && !t.hidden);
    if (!track) return;

    const isVideoType = trackType === 'video';
    const duration = media.duration_ms ? media.duration_ms / 1000 : (isVideoType ? 2.0 : 3.0);

    const start = clipsOnTrack(track.id).reduce((max, c) => Math.max(max, c.start + c.duration), 0);

    snapshot();

    timeline.value.clips.push({
        id: uid('c'),
        trackId: track.id,
        type: trackType === 'video' ? (media.mime?.startsWith('image') ? 'still' : 'video') : trackType,
        assetId: media.id,
        start: Math.round(start * 1000) / 1000,
        sourceIn: 0,
        sourceOut: null,
        duration: Math.round(duration * 1000) / 1000,
        volume: 1,
        muted: false,
        fadeIn: 0,
        fadeOut: 0,
        transition: { type: 'none', duration: 0 },
        label: media.label ?? `Asset #${media.id}`,
    });

    scheduleSave();
}

function deleteClip() {
    if (!selectedClip.value) return;
    snapshot();
    timeline.value.clips = timeline.value.clips.filter((c) => c.id !== selectedClip.value.id);
    selectedClipId.value = null;
    save();
}

function duplicateClip() {
    if (!selectedClip.value) return;
    snapshot();
    const copy = { ...JSON.parse(JSON.stringify(selectedClip.value)), id: uid('c'), start: selectedClip.value.start + selectedClip.value.duration };
    timeline.value.clips.push(copy);
    selectedClipId.value = copy.id;
    save();
}

function splitAtPlayhead() {
    if (!selectedClip.value) return;
    const clip = selectedClip.value;
    const cut = playhead.value;
    if (cut <= clip.start + 0.05 || cut >= clip.start + clip.duration - 0.05) return;

    snapshot();

    const left = { ...JSON.parse(JSON.stringify(clip)) };
    const right = { ...JSON.parse(JSON.stringify(clip)), id: uid('c') };

    left.duration = Math.round((cut - clip.start) * 1000) / 1000;
    left.sourceOut = clip.sourceOut != null ? clip.sourceIn + left.duration : null;
    right.start = Math.round(cut * 1000) / 1000;
    right.duration = Math.round((clip.start + clip.duration - cut) * 1000) / 1000;
    right.sourceIn = clip.sourceIn + left.duration;

    timeline.value.clips = timeline.value.clips.filter((c) => c.id !== clip.id);
    timeline.value.clips.push(left, right);
    selectedClipId.value = right.id;
    save();
}

// ------------------------------------------------------------ drag/trim

function onClipMouseDown(event, clip, mode) {
    if (event.button !== 0) return;
    event.stopPropagation();
    selectClip(clip);
    dragState.value = {
        mode, // 'move' | 'trim-start' | 'trim-end'
        clipId: clip.id,
        originX: event.clientX,
        originStart: clip.start,
        originDuration: clip.duration,
        originSourceIn: clip.sourceIn ?? 0,
        originSourceOut: clip.sourceOut,
        moved: false,
    };
    window.addEventListener('mousemove', onDragMove);
    window.addEventListener('mouseup', onDragEnd);
}

function onDragMove(event) {
    const state = dragState.value;
    if (!state) return;

    const dt = (event.clientX - state.originX) / pxPerSecond.value;

    if (Math.abs(event.clientX - state.originX) > 3) state.moved = true;

    const clip = timeline.value.clips.find((c) => c.id === state.clipId);
    if (!clip) return;

    if (state.mode === 'move') {
        let start = Math.max(0, state.originStart + dt);
        if (snapEnabled.value) start = snap(start);
        clip.start = Math.round(start * 1000) / 1000;
    } else if (state.mode === 'trim-start') {
        const maxDelta = state.originDuration - 0.1;
        const delta = Math.min(maxDelta, Math.max(-state.originStart, dt));
        if (snapEnabled.value) {
            const snapped = snap(state.originStart + delta);
            if (snapped !== state.originStart) {
                clip.start = snapped;
                clip.duration = Math.round((state.originDuration - (snapped - state.originStart)) * 1000) / 1000;
                clip.sourceIn = state.originSourceIn + (snapped - state.originStart);
                return;
            }
        }
        clip.start = Math.round((state.originStart + delta) * 1000) / 1000;
        clip.duration = Math.round((state.originDuration - delta) * 1000) / 1000;
        clip.sourceIn = Math.max(0, state.originSourceIn + delta);
    } else if (state.mode === 'trim-end') {
        const duration = Math.max(0.1, state.originDuration + dt);
        clip.duration = Math.round(duration * 1000) / 1000;
    }
}

function snap(value) {
    const threshold = 6 / pxPerSecond.value;
    for (const clip of timeline.value.clips) {
        for (const edge of [clip.start, clip.start + clip.duration]) {
            if (Math.abs(value - edge) < threshold) return edge;
        }
    }
    return value;
}

function onDragEnd() {
    const state = dragState.value;
    dragState.value = null;
    window.removeEventListener('mousemove', onDragMove);
    window.removeEventListener('mouseup', onDragEnd);
    if (state?.moved) save();
}

// ------------------------------------------------------------ playhead

const rulerEl = ref(null);
const tracksEl = ref(null);

function seekFromEvent(event) {
    const rect = tracksEl.value?.getBoundingClientRect();
    if (!rect) return;
    playhead.value = Math.max(0, Math.min(totalDuration.value, (event.clientX - rect.left + tracksEl.value.scrollLeft) / pxPerSecond.value));
    syncPreview();
}

function seekBy(delta) {
    playhead.value = Math.max(0, Math.min(totalDuration.value, playhead.value + delta));
    syncPreview();
}

function togglePlay() {
    playing.value = !playing.value;
    if (playing.value) {
        startPlayback();
    } else {
        stopPlayback();
    }
}

let playTimer = null;
let rafTimer = null;

function startPlayback() {
    const active = activeVideoClip.value;
    const el = videoElements.value[active?.id];
    if (el) {
        el.currentTime = Math.max(0, playhead.value - active.start);
        el.play().catch(() => {});
    }
    audioElements.value.forEach(({ clip, el }) => {
        if (playhead.value >= clip.start && playhead.value < clip.start + clip.duration && !clip.muted) {
            el.currentTime = Math.max(0, playhead.value - clip.start);
            el.volume = Math.min(1, clip.volume ?? 1);
            el.play().catch(() => {});
        }
    });
}

function stopPlayback() {
    videoElements.value.forEach((el) => el.pause());
    audioElements.value.forEach(({ el }) => el.pause());
}

// Preview: one hidden <video>/<audio> per clip; only the active one shows.
const videoElements = ref({});
const audioElements = ref([]);

const activeVideoClip = computed(() => {
    const videoTrack = timeline.value.tracks.find((t) => t.type === 'video' && !t.hidden);
    if (!videoTrack) return null;
    return clipsOnTrack(videoTrack.id).find(
        (c) => playhead.value >= c.start && playhead.value < c.start + c.duration,
    ) ?? null;
});

const activeVideoUrl = computed(() => {
    const clip = activeVideoClip.value;
    if (!clip) return null;
    return mediaById.value[clip.assetId]?.url ?? null;
});

function syncPreview() {
    const clip = activeVideoClip.value;
    const el = clip ? videoElements.value[clip.id] : null;
    if (el && clip) {
        try { el.currentTime = Math.max(0, playhead.value - clip.start); } catch { /* not seekable yet */ }
    }
}

function tick() {
    if (playing.value) {
        playhead.value += 0.1;
        if (playhead.value >= totalDuration.value - 0.05) {
            playing.value = false;
            stopPlayback();
        }
    }
    rafTimer = setTimeout(tick, 100);
}

onMounted(() => {
    rafTimer = setTimeout(tick, 100);
});

onBeforeUnmount(() => {
    clearTimeout(rafTimer);
    stopPlayback();
});

watch(activeVideoClip, (clip, previous) => {
    if (previous && videoElements.value[previous.id]) {
        videoElements.value[previous.id].pause();
    }
    if (playing.value && clip) {
        const el = videoElements.value[clip.id];
        if (el) {
            el.currentTime = Math.max(0, playhead.value - clip.start);
            el.play().catch(() => {});
        }
    }
});

// -------------------------------------------------------- properties

const propertyForm = useForm({
    volume: 1,
    fadeIn: 0,
    fadeOut: 0,
    muted: false,
    transition_type: 'none',
    transition_duration: 0,
});

watch(selectedClip, (clip) => {
    if (!clip) return;
    propertyForm.volume = clip.volume ?? 1;
    propertyForm.fadeIn = clip.fadeIn ?? 0;
    propertyForm.fadeOut = clip.fadeOut ?? 0;
    propertyForm.muted = clip.muted ?? false;
    propertyForm.transition_type = clip.transition?.type ?? 'none';
    propertyForm.transition_duration = clip.transition?.duration ?? 0;
});

function applyProperties() {
    if (!selectedClip.value) return;
    snapshot();
    const clip = selectedClip.value;
    clip.volume = Number(propertyForm.volume);
    clip.fadeIn = Math.min(Number(propertyForm.fadeIn), clip.duration / 2);
    clip.fadeOut = Math.min(Number(propertyForm.fadeOut), clip.duration / 2);
    clip.muted = Boolean(propertyForm.muted);
    clip.transition = {
        type: propertyForm.transition_type,
        duration: Number(propertyForm.transition_duration),
    };
    save();
}

// ------------------------------------------------------------- export

const exportForm = useForm({});

function exportTimeline() {
    if (!confirm('Export the saved timeline to the final MP4 now?')) return;
    save();
    exportForm.post(route('editor.export', [props.project.id, props.video.id]), {
        preserveScroll: true,
        onSuccess: () => startExportPolling(),
    });
}

const pollTimer = ref(null);

function startExportPolling() {
    if (pollTimer.value !== null) return;
    pollTimer.value = setInterval(() => {
        router.reload({ only: ['exportJobs', 'exportActive', 'exportedAsset'] });
        if (!props.exportActive) stopExportPolling();
    }, 3000);
}

function stopExportPolling() {
    if (pollTimer.value !== null) {
        clearInterval(pollTimer.value);
        pollTimer.value = null;
    }
}

onBeforeUnmount(stopExportPolling);

const activeExportJob = computed(() => props.exportJobs.find((j) => ['queued', 'running'].includes(j.status)) ?? null);
const latestExportJob = computed(() => props.exportJobs[0] ?? null);

const mediaGroups = computed(() => {
    const groups = {};
    props.media.forEach((item) => {
        const key = ['SceneClip', 'Video'].includes(item.type) ? 'video'
            : item.type === 'SceneImage' ? 'still'
                : ['Music', 'Sfx'].includes(item.type) ? 'music'
                    : 'audio';
        (groups[key] ??= []).push(item);
    });
    return groups;
});
</script>

<template>
    <AppLayout :project="props.project" :video="props.video" title="Video Editor">
        <div class="flex h-[calc(100vh-4rem)] flex-col">
            <!-- Toolbar -->
            <div class="flex flex-wrap items-center gap-2 border-b border-gray-200 bg-white px-4 py-2 dark:border-gray-700 dark:bg-gray-800">
                <BaseButton variant="secondary" :disabled="historyMeta.undo === 0" title="Undo" @click="undo">↶</BaseButton>
                <BaseButton variant="secondary" :disabled="historyMeta.redo === 0" title="Redo" @click="redo">↷</BaseButton>
                <span class="mx-1 h-6 w-px bg-gray-200 dark:bg-gray-700" />
                <BaseButton variant="secondary" @click="togglePlay">{{ playing ? 'Pause' : 'Play' }}</BaseButton>
                <span class="rounded bg-gray-100 px-2 py-1 font-mono text-xs dark:bg-gray-700">
                    {{ playhead.toFixed(2) }}s
                </span>
                <span class="mx-1 h-6 w-px bg-gray-200 dark:bg-gray-700" />
                <BaseButton variant="secondary" :disabled="!selectedClip" title="Split at playhead" @click="splitAtPlayhead">✂ Split</BaseButton>
                <BaseButton variant="secondary" :disabled="!selectedClip" @click="duplicateClip">Duplicate</BaseButton>
                <BaseButton variant="danger" :disabled="!selectedClip" @click="deleteClip">Delete</BaseButton>
                <label class="ml-2 flex items-center gap-1 text-xs text-gray-600 dark:text-gray-300">
                    <input v-model="snapEnabled" type="checkbox" /> Snap
                </label>
                <span class="mx-1 h-6 w-px bg-gray-200 dark:bg-gray-700" />
                <label class="flex items-center gap-1 text-xs text-gray-600 dark:text-gray-300">
                    Zoom
                    <input type="range" min="20" max="200" :value="pxPerSecond" class="w-24" @input="pxPerSecond = Number($event.target.value)" />
                </label>
                <span class="flex-1" />
                <span v-if="dirty" class="text-xs text-amber-600 dark:text-amber-400">Unsaved changes…</span>
                <span v-else-if="saving" class="text-xs text-gray-500">Saving…</span>
                <span v-else class="text-xs text-gray-500">Saved (v{{ savedVersion }})</span>
                <BaseButton variant="secondary" @click="save">Save</BaseButton>
                <BaseButton variant="primary" :disabled="props.exportActive || dirty" @click="exportTimeline">
                    {{ props.exportActive ? 'Exporting…' : 'Export MP4' }}
                </BaseButton>
            </div>

            <p v-if="saveError || conflict" class="bg-red-50 px-4 py-2 text-xs text-red-700 dark:bg-red-900/20 dark:text-red-300">
                {{ saveError }} <button v-if="conflict" class="underline" @click="reloadTimeline">Reload latest</button>
            </p>

            <div class="flex min-h-0 flex-1">
                <!-- Media library -->
                <aside class="w-60 shrink-0 overflow-y-auto border-r border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-2 text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">Media library</h2>
                    <template v-for="(items, group) in mediaGroups" :key="group">
                        <h3 class="mb-1 mt-3 text-[10px] font-semibold uppercase text-gray-400">
                            {{ group === 'video' ? 'Video clips' : group === 'still' ? 'Scene images' : group === 'music' ? 'Music / SFX' : 'Audio' }}
                        </h3>
                        <ul class="space-y-1">
                            <li v-for="item in items" :key="item.id">
                                <div class="flex items-center gap-1 rounded border border-gray-100 p-1 text-[11px] dark:border-gray-700">
                                    <img v-if="item.mime?.startsWith('image')" :src="item.url" class="h-8 w-8 rounded object-cover" alt="" />
                                    <span class="flex-1 truncate">{{ item.label }}</span>
                                    <span class="flex flex-col">
                                        <button v-if="group === 'video' || group === 'still'" class="text-blue-600 hover:underline" @click="addMediaToTrack(item, 'video')">+V</button>
                                        <button v-if="group !== 'video' && group !== 'still'" class="text-emerald-600 hover:underline" @click="addMediaToTrack(item, group === 'music' ? 'music' : 'sfx')">+S</button>
                                        <button v-if="group === 'audio'" class="text-teal-600 hover:underline" @click="addMediaToTrack(item, 'narration')">+N</button>
                                        <button v-if="group === 'audio'" class="text-sky-600 hover:underline" @click="addMediaToTrack(item, 'dialogue')">+D</button>
                                    </span>
                                </div>
                            </li>
                        </ul>
                    </template>
                </aside>

                <!-- Timeline + preview -->
                <div class="flex min-w-0 flex-1 flex-col">
                    <!-- Preview -->
                    <div class="flex h-64 items-center justify-center border-b border-gray-200 bg-black dark:border-gray-700">
                        <div class="relative h-full" style="aspect-ratio: 9/16;">
                            <div v-if="activeVideoUrl" class="absolute inset-0 flex items-center justify-center">
                                <img v-if="activeVideoClip && (mediaById[activeVideoClip.assetId]?.mime ?? '').startsWith('image')" :src="activeVideoUrl" class="h-full w-full object-contain" alt="" />
                                <video
                                    v-show="activeVideoClip && !(mediaById[activeVideoClip.assetId]?.mime ?? '').startsWith('image')"
                                    :ref="(el) => { if (activeVideoClip) videoElements[activeVideoClip.id] = el }"
                                    :src="activeVideoUrl"
                                    class="h-full w-full object-contain"
                                    playsinline
                                />
                            </div>
                            <div v-else class="flex h-full items-center justify-center text-sm text-gray-500">No clip at playhead</div>
                        </div>
                        <!-- Hidden audio elements -->
                        <template v-for="clip in timeline.clips.filter((c) => ['dialogue', 'narration', 'music', 'sfx'].includes(c.type))" :key="clip.id">
                            <audio
                                v-if="mediaById[clip.assetId]"
                                :ref="(el) => { audioElements = audioElements.filter((a) => a.clip.id !== clip.id); if (el) audioElements.push({ clip, el }) }"
                                :src="mediaById[clip.assetId].url"
                                preload="auto"
                            />
                        </template>
                    </div>

                    <!-- Timeline -->
                    <div ref="tracksEl" class="min-h-0 flex-1 overflow-auto">
                        <!-- Ruler -->
                        <div ref="rulerEl" class="sticky top-0 z-10 flex h-6 bg-gray-50 dark:bg-gray-900" :style="{ width: `${timelineWidth + 120}px` }" @mousedown="seekFromEvent">
                            <div class="w-[120px] shrink-0 border-r border-gray-200 dark:border-gray-700" />
                            <div class="relative flex-1">
                                <div v-for="s in Math.ceil(totalDuration)" :key="s" class="absolute top-0 h-full border-l border-gray-200 pl-1 text-[9px] text-gray-400 dark:border-gray-700" :style="{ left: `${(s - 1) * pxPerSecond}px` }">
                                    {{ s - 1 }}s
                                </div>
                            </div>
                        </div>

                        <!-- Tracks -->
                        <div class="relative" :style="{ width: `${timelineWidth + 120}px` }">
                            <div v-for="track in visibleTracks" :key="track.id" class="flex border-b border-gray-200 dark:border-gray-700">
                                <div class="sticky left-0 z-10 flex w-[120px] shrink-0 items-center border-r border-gray-200 bg-white px-2 text-xs font-medium dark:border-gray-700 dark:bg-gray-800">
                                    <span :class="['truncate rounded px-1.5 py-0.5 text-[10px] font-semibold', TRACK_COLORS[track.type]]">{{ TRACK_LABELS[track.type] ?? track.name }}</span>
                                </div>
                                <div class="relative h-14 flex-1" @mousedown="seekFromEvent">
                                    <div
                                        v-for="clip in clipsOnTrack(track.id)"
                                        :key="clip.id"
                                        :class="[
                                            'absolute top-1 flex h-12 select-none items-center overflow-hidden rounded border text-[10px]',
                                            TRACK_COLORS[track.type],
                                            selectedClipId === clip.id ? 'ring-2 ring-blue-500' : '',
                                        ]"
                                        :style="clipStyle(clip)"
                                        :title="clip.label"
                                        @mousedown="onClipMouseDown($event, clip, 'move')"
                                    >
                                        <div class="absolute left-0 top-0 h-full w-2 cursor-w-resize bg-black/10" @mousedown.stop="onClipMouseDown($event, clip, 'trim-start')" />
                                        <div class="absolute right-0 top-0 h-full w-2 cursor-e-resize bg-black/10" @mousedown.stop="onClipMouseDown($event, clip, 'trim-end')" />
                                        <span class="pointer-events-none truncate px-2.5">
                                            {{ clip.label || clip.type }}<template v-if="clip.muted"> · muted</template><template v-if="clip.type === 'subtitle' && clip.text"> · {{ clip.text.slice(0, 30) }}</template>
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Playhead -->
                            <div class="pointer-events-none absolute top-0 bottom-0 z-20 w-px bg-red-500" :style="{ left: `${120 + playhead * pxPerSecond}px` }" />
                        </div>
                    </div>
                </div>

                <!-- Properties -->
                <aside class="w-64 shrink-0 overflow-y-auto border-l border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                    <h2 class="mb-2 text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">Clip properties</h2>
                    <template v-if="selectedClip">
                        <p class="mb-2 text-[11px] text-gray-500 dark:text-gray-400">
                            {{ selectedClip.label || selectedClip.type }}<br />
                            start {{ selectedClip.start.toFixed(2) }}s · duration {{ selectedClip.duration.toFixed(2) }}s
                            <template v-if="selectedClip.sourceIn != null"> · source in {{ selectedClip.sourceIn.toFixed(2) }}s</template>
                        </p>
                        <div class="space-y-2 text-xs">
                            <div v-if="selectedClip.type !== 'subtitle'">
                                <label class="block text-gray-600 dark:text-gray-300">Volume ({{ propertyForm.volume }})</label>
                                <input v-model="propertyForm.volume" type="range" min="0" max="2" step="0.05" class="w-full" />
                            </div>
                            <label class="flex items-center gap-1 text-gray-600 dark:text-gray-300">
                                <input v-model="propertyForm.muted" type="checkbox" /> Mute
                            </label>
                            <div v-if="selectedClip.type !== 'subtitle'">
                                <label class="block text-gray-600 dark:text-gray-300">Fade in (s)</label>
                                <TextInput v-model="propertyForm.fadeIn" type="number" step="0.1" :min="0" :max="selectedClip.duration / 2" />
                            </div>
                            <div v-if="selectedClip.type !== 'subtitle'">
                                <label class="block text-gray-600 dark:text-gray-300">Fade out (s)</label>
                                <TextInput v-model="propertyForm.fadeOut" type="number" step="0.1" :min="0" :max="selectedClip.duration / 2" />
                            </div>
                            <div v-if="selectedClip.trackId === (timeline.tracks.find(t => t.type === 'video')?.id)">
                                <label class="block text-gray-600 dark:text-gray-300">Transition (in)</label>
                                <SelectInput v-model="propertyForm.transition_type" class="w-full">
                                    <option value="none">None</option>
                                    <option value="fade">Fade</option>
                                    <option value="dissolve">Dissolve</option>
                                </SelectInput>
                                <TextInput v-model="propertyForm.transition_duration" type="number" step="0.1" :min="0" :max="2" class="mt-1" />
                            </div>
                            <div v-if="selectedClip.type === 'subtitle'">
                                <label class="block text-gray-600 dark:text-gray-300">Subtitle text</label>
                                <TextArea v-model="selectedClip.text" :rows="4" class="w-full" />
                            </div>
                            <BaseButton variant="primary" class="w-full" @click="applyProperties">Apply</BaseButton>
                        </div>
                    </template>
                    <p v-else class="text-xs text-gray-500 dark:text-gray-400">Select a clip to edit its properties.</p>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>
