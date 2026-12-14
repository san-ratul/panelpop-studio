<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/*
 * Phase 5 benchmark launcher: builds the benchmark manifest from the
 * ACTUAL preset configurations (config/local_ai.php) and the four fixed
 * benchmark texts, runs scripts/benchmark_voice_presets.py with the
 * VoxCPM2 venv (real synthesis through the running helper service), and
 * writes the results JSON + a Markdown report.
 *
 * Requirements: VoxCPM2 service running; the ten preset reference samples
 * on the private disk (scripts/seed_local_voice_presets.php first).
 */

require 'E:/video-generator/vendor/autoload.php';
$app = require 'E:/video-generator/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$presets = (array) config('local_ai.voxcpm2.presets', []);
$disk = (string) config('local_ai.voxcpm2.preset_disk', 'media-private');
$storage = Storage::disk($disk);

$venvPython = 'F:/AI/VoxCPM2/venv/Scripts/python.exe';

$tests = [
    ['id' => 'A', 'name' => 'Conversational Dialogue', 'text' => 'Okay, so what do you want to do today? I was thinking we could walk to the park first. There is an ice cream stand near the fountain. Last time we got there too late, remember? This time we leave early!'],
    ['id' => 'B', 'name' => 'Story Narration', 'text' => 'The little village woke up under a blanket of soft grey clouds. Rain had fallen all night, and the streets still shone like polished mirrors. Down by the harbour, an old fisherman counted his nets one last time before the boats came home. Somewhere above the hills, the first light of morning broke through, and the whole valley seemed to breathe again.'],
    ['id' => 'C', 'name' => 'Emotional Dialogue', 'text' => 'I cannot believe it! We actually won! Wait, what is that sound over there? You found my lost ring? Oh no, I almost cried. This is the happiest day of my life. But she said she never wanted to see us again. That made me really sad.'],
    ['id' => 'D', 'name' => 'Child-Friendly Dialogue', 'text' => 'Hi, I am Pip! This is my best friend, Bo the bunny. Do you want to play hide and seek with us? One, two, three... ready or not, here I come! Wow, you found the best hiding spot ever!'],
];

$manifestPresets = [];

foreach ($presets as $slug => $preset) {
    $samplePath = (string) $preset['sample_path'];

    if (! $storage->exists($samplePath)) {
        echo "missing reference sample for {$slug} — run scripts/seed_local_voice_presets.php first\n";
        exit(1);
    }

    $manifestPresets[] = [
        'slug' => $slug,
        'label' => $preset['label'],
        'category' => $preset['category'],
        'target_f0' => (float) $preset['f0_target'],
        'cfg_value' => (float) $preset['cfg_value'],
        'inference_timesteps' => (int) $preset['inference_timesteps'],
        'speed' => (float) $preset['speed'],
        'transcript' => (string) $preset['transcript'],
        'reference_wav' => str_replace('\\', '/', $storage->path($samplePath)),
    ];
}

$manifest = [
    'output_dir' => str_replace('\\', '/', $storage->path('voxcpm2-benchmarks')),
    'results_path' => str_replace('\\', '/', $storage->path('voxcpm2-benchmarks/results.json')),
    'presets' => $manifestPresets,
    'tests' => $tests,
];

$manifestFile = sys_get_temp_dir().'/panelpop_benchmark_manifest.json';
file_put_contents($manifestFile, json_encode($manifest));

$bench = 'E:/video-generator/scripts/benchmark_voice_presets.py';

$process = new Process([$venvPython, $bench, $manifestFile]);
$process->setTimeout(3600);
$process->run();

echo $process->getOutput();
if (! $process->isSuccessful()) {
    echo 'benchmark failed: '.substr($process->getErrorOutput(), -800)."\n";
    exit(1);
}
