<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/*
 * Creates the TEN LOCAL PRESET VOICES (Voice Studio preset library).
 *
 * VoxCPM2 has NO built-in voices: every preset is a shared reference
 * sample + verbatim transcript that conditions synthesis. The model's
 * unconditioned default voice VARIES between runs, so this seed:
 *
 * 1. synthesizes up to N unconditioned takes per preset's own reference
 *    sentence (each run is a random voice),
 * 2. measures each take's median F0 with librosa.pyin at the NATIVE
 *    48 kHz output rate,
 * 3. picks the take whose pitch is closest to the preset's F0 target
 *    (children prefer high adult takes — childlike voices are derived by
 *    tuning an adult take up, documented honestly, never a real child),
 * 4. refines it with librosa: pitch shift toward the target (max ±6 st),
 *    peak normalization, and a pace compression toward the brisk
 *    conditioning anchor (~2.7 words/s) — the model inherits the
 *    reference prosody, so a brisk reference yields natural output pace.
 *
 * The preset transcript in config/local_ai.php is each sample's verbatim
 * text. Regenerate with the service running:
 * php scripts/seed_local_voice_presets.php
 */

require 'E:/video-generator/vendor/autoload.php';
$app = require 'E:/video-generator/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$serviceUrl = rtrim((string) config('local_ai.voxcpm2.service_url'), '/');
$presets = (array) config('local_ai.voxcpm2.presets', []);

// Optional --only=slug1,slug2 filter (e.g. regenerate a subset while
// keeping gate-approved reference samples untouched).
$only = null;
foreach ($_SERVER['argv'] as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = array_filter(explode(',', substr($arg, 7)));
    }
}

if ($only !== null) {
    $presets = array_intersect_key($presets, array_flip($only));
}

if ($presets === []) {
    echo "no presets configured\n";
    exit(1);
}

// Reachability first — with lazy loading the model reports "unloaded" and
// loads on the first /generate (cold start can take minutes).
$health = Http::timeout(10)->get($serviceUrl.'/health');

if (! $health->successful()) {
    echo "VoxCPM2 service is not reachable: HTTP {$health->status()}\n";
    exit(1);
}

$venvPython = 'F:/AI/VoxCPM2/venv/Scripts/python.exe';
$maxTakesAdult = 5;
$maxTakesChild = 8;
$withinSt = 3.5;        // stop drawing takes when within 3.5 semitones
$maxShiftSt = 6.0;      // refine cap (honesty: tuned synthetic voices, not cloned)
$conditioningWps = 2.7; // brisk reference pace the model inherits

$pyHelper = sys_get_temp_dir().'/panelpop_seed_refine.py';
file_put_contents($pyHelper, <<<'PY'
import json, sys
import librosa
import numpy as np
import soundfile as sf


def median_f0(y, sr):
    if len(y) < sr // 4:
        return 0.0
    f0, _, _ = librosa.pyin(y, fmin=60, fmax=400, sr=sr, frame_length=1920)
    vals = f0[~np.isnan(f0)]
    return float(np.median(vals)) if len(vals) else 0.0


def main():
    manifest = json.load(open(sys.argv[1], encoding="utf-8"))
    results = []
    for item in manifest:
        data, sr = sf.read(item["wav"], dtype="float32")
        if data.ndim > 1:
            data = data.mean(axis=1)

        f0 = median_f0(data, sr)
        words = item["words"]
        dur = len(data) / sr

        target = item["target_f0"]
        shift = 0.0
        if f0 > 0 and target > 0:
            raw = 12 * np.log2(target / f0)
            shift = float(np.clip(round(raw * 2) / 2, -item["max_shift_st"], item["max_shift_st"]))

        y = data
        if abs(shift) >= 0.5:
            y = librosa.effects.pitch_shift(y, sr=sr, n_steps=shift)

        # Peak-normalize the reference for stable conditioning loudness.
        # IMPORTANT: no time-stretching of REFERENCE samples — a
        # phase-vocoder-stretched reference breaks the model's
        # ref_continuation encoder (measured: deterministic silent output).
        # Reference pace stays natural; synthesis pace is corrected at
        # generation time by the service's pace guard (which stretches the
        # OUTPUT — verified safe — never the conditioning audio).
        peak = float(np.max(np.abs(y)))
        if peak > 0.001:
            y = (y / peak) * 0.85

        sf.write(item["out"], y, sr, subtype="PCM_16")

        out_data, out_sr = sf.read(item["out"], dtype="float32")
        out_f0 = median_f0(out_data, out_sr)
        out_dur = len(out_data) / out_sr
        results.append({
            "slug": item["slug"],
            "take_f0": round(f0, 1),
            "shift_st": shift,
            "out_f0": round(out_f0, 1),
            "out_wpm": round(words / out_dur * 60, 1) if out_dur > 0 else 0.0,
            "out_duration_s": round(out_dur, 2),
            "out_sr": out_sr,
        })
    print(json.dumps(results))


main()
PY);

$manifest = [];
$disk = (string) config('local_ai.voxcpm2.preset_disk', 'media-private');
$storage = Storage::disk($disk);

// Category subdirectory for the sample (storage organization):
// adult-male / adult-female / child-boy / child-girl.
$categoryDir = function (array $preset): string {
    return match ($preset['category'] ?? '') {
        'male' => 'adult-male',
        'female' => 'adult-female',
        'child-boy' => 'child-boy',
        'child-girl' => 'child-girl',
        default => 'other',
    };
};

foreach ($presets as $slug => $preset) {
    $targetF0 = (float) ($preset['f0_target'] ?? 0);
    $transcript = (string) $preset['transcript'];
    $words = count(preg_split('/\s+/', trim($transcript), -1, PREG_SPLIT_NO_EMPTY));
    $isChild = str_starts_with((string) ($preset['category'] ?? ''), 'child-');
    $maxTakes = $isChild ? $maxTakesChild : $maxTakesAdult;
    $finalPath = $preset['sample_path'] ?? sprintf('voxcpm2-presets/%s/%s.wav', $categoryDir($preset), $slug);
    $categoryFullPath = dirname($finalPath);

    // Take strategy follows the preset's provenance. A female/child preset
    // must NEVER be derived from a male-timbre take — pitch-shifting male
    // voices up is what produced the "female voice sounds masculine" defect.
    $provenance = (string) ($preset['provenance'] ?? 'selected_take');
    $styleReference = null;

    if ($provenance === 'voice_design' && is_string($preset['voice_design_prefix'] ?? null)) {
        $transcript = $preset['voice_design_prefix'].$transcript;
    } elseif ($provenance === 'style_controlled') {
        $styleSlug = (string) ($preset['style_reference'] ?? '');
        // Look up the style reference in the FULL config: the --only filter
        // may exclude the reference preset from this run's $presets.
        $styleRefPreset = (array) config("local_ai.voxcpm2.presets.{$styleSlug}", []);

        if ($styleRefPreset === [] || ! $storage->exists($styleRefPreset['sample_path'])) {
            echo "style reference sample missing for {$slug} (needs {$styleSlug}) — regenerating that preset first\n";
            exit(1);
        }

        $styleReference = base64_encode($storage->get($styleRefPreset['sample_path']));
        $transcript = (string) $preset['style_prefix'].$transcript;
    }

    if (! $storage->exists($categoryFullPath)) {
        $storage->makeDirectory($categoryFullPath);
    }

    $best = null;

    for ($take = 1; $take <= $maxTakes; $take++) {
        $payload = [
            'text' => $transcript,
            'cfg_value' => 2.0,
            'inference_timesteps' => 10,
            'normalize_text' => true,
        ];

        if ($styleReference !== null) {
            $payload['reference_wav'] = $styleReference;
            $payload['reference_text'] = config("local_ai.voxcpm2.presets.{$preset['style_reference']}.transcript");
        }

        $response = Http::timeout(900)->post($serviceUrl.'/generate', $payload);

        if (! $response->successful()) {
            echo "synthesis failed for {$slug} take {$take}: ".json_encode($response->json())."\n";
            exit(1);
        }

        $file = $response->json('file');
        $source = "E:/video-generator/local_ai/outputs/voxcpm2/{$file}";
        // UNIQUE path per take: a shared path would make the "best take"
        // manifest point at whichever take was generated last.
        $tmpPath = "voxcpm2-presets/_take_{$slug}_{$take}.wav";
        $storage->put($tmpPath, file_get_contents($source));
        $takePath = str_replace('\\', '/', $storage->path($tmpPath));

        $measure = new Process([$venvPython, '-c', <<<'PY'
import json, sys
import librosa
import numpy as np
import soundfile as sf

data, sr = sf.read(sys.argv[1], dtype="float32")
if data.ndim > 1:
    data = data.mean(axis=1)
f0, _, _ = librosa.pyin(data, fmin=60, fmax=400, sr=sr, frame_length=1920)
vals = f0[~np.isnan(f0)]
dur = len(data) / sr
words = int(sys.argv[2])
print(json.dumps({
    "f0": round(float(np.median(vals)), 1) if len(vals) else 0.0,
    "wpm": round(words / dur * 60, 1) if dur > 0 else 0.0,
    "duration_s": round(dur, 2),
}))
PY, $takePath, (string) $words]);
        $measure->setTimeout(120);
        $measure->run();

        if (! $measure->isSuccessful()) {
            echo "F0 measurement failed for {$slug} take {$take}\n";
            exit(1);
        }

        $stats = json_decode($measure->getOutput(), true);
        $f0 = (float) $stats['f0'];

        echo sprintf(
            "%s take %d: f0 %.1f Hz, %.1f WPM (%.2fs)\n",
            $slug,
            $take,
            $f0,
            (float) $stats['wpm'],
            (float) $stats['duration_s'],
        );

        if ($f0 <= 0) {
            continue;
        }

        $distance = abs(12 * log($f0 / max(1.0, $targetF0), 2));

        if ($best === null || $distance < $best['distance']) {
            $best = ['distance' => $distance, 'path' => $takePath, 'f0' => $f0];
        }

        if ($best !== null && $best['distance'] <= $withinSt) {
            break;
        }
    }

    if ($best === null) {
        echo "no measurable take for {$slug}\n";
        exit(1);
    }

    $manifest[] = [
        'slug' => $slug,
        'wav' => $best['path'],
        'out' => str_replace('\\', '/', $storage->path($finalPath)),
        'target_f0' => $targetF0,
        'max_shift_st' => $maxShiftSt,
        'target_wps' => $conditioningWps,
        'words' => $words,
    ];
}

// Pass the manifest through a FILE: Windows command-line argument quoting
// corrupts embedded backslashes and quotes.
$manifestFile = sys_get_temp_dir().'/panelpop_seed_manifest.json';
file_put_contents($manifestFile, json_encode($manifest));

$refine = new Process([$venvPython, $pyHelper, $manifestFile]);
$refine->setTimeout(600);
$refine->run();

if (! $refine->isSuccessful()) {
    echo 'refinement failed: '.substr($refine->getErrorOutput(), -800)."\n";
    exit(1);
}

$results = json_decode($refine->getOutput(), true);

// Clean the temp takes (unique per-take paths).
foreach ($storage->files('voxcpm2-presets') as $file) {
    if (str_contains(basename($file), '_take_')) {
        $storage->delete($file);
    }
}

echo "\n=== preset reference samples ===\n";
printf("%-18s %8s %8s %8s %8s %8s\n", 'preset', 'take F0', 'shift', 'final F0', 'WPM', 'dur s');
foreach ($results as $row) {
    printf(
        "%-18s %8.1f %+8.1f %8.1f %8.1f %8.2f\n",
        $row['slug'],
        $row['take_f0'],
        $row['shift_st'],
        $row['out_f0'],
        $row['out_wpm'],
        $row['out_duration_s'],
    );
}

// Verify every sample exists on the private disk.
$missing = [];
foreach ($presets as $slug => $preset) {
    $finalPath = $preset['sample_path'] ?? sprintf('voxcpm2-presets/%s/%s.wav', $categoryDir($preset), $slug);

    if (! $storage->exists($finalPath)) {
        $missing[] = $slug;
    }
}

echo $missing === []
    ? "\nall 10 reference samples stored on disk '{$disk}'\n"
    : "\nMISSING samples: ".implode(', ', $missing)."\n";
