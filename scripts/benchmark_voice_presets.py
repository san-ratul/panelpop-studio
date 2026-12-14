"""Voice preset benchmark harness (Phase 5).

Synthesizes the four benchmark texts with every configured preset through
the running VoxCPM2 helper service (the exact production request shape the
Laravel adapter sends: reference WAV + transcript + cfg/timesteps/speed),
analyzes the real audio, and writes a JSON results file.

Run via scripts/benchmark_voice_presets.php (which builds the manifest from
config/local_ai.php):
  php scripts/benchmark_voice_presets.php
"""
import base64
import json
import os
import sys
import time
import urllib.request

import librosa
import numpy as np
import soundfile as sf

BASE = os.environ.get("VOXCPM2_SERVICE_URL", "http://127.0.0.1:7902")


def synthesize(body: dict) -> dict:
    req = urllib.request.Request(
        BASE + "/generate",
        data=json.dumps(body).encode(),
        headers={"Content-Type": "application/json"},
        method="POST",
    )
    started = time.time()
    result = json.loads(urllib.request.urlopen(req, timeout=1200).read())
    result["http_roundtrip_ms"] = int((time.time() - started) * 1000)
    return result


def analyze(path: str, text: str) -> dict:
    data, sr = sf.read(path, dtype="float32")
    if data.ndim > 1:
        data = data.mean(axis=1)
    dur = len(data) / sr
    words = len(text.split())

    f0, _, _ = librosa.pyin(data, fmin=60, fmax=500, sr=sr, frame_length=1920)
    vals = f0[~np.isnan(f0)]

    # Silence: fraction of 50 ms frames under -40 dBFS, plus long internal
    # gaps (>= 250 ms) that would feel like dead air.
    frame_len = int(sr * 0.05)
    frame_count = max(0, (len(data) - frame_len) // frame_len + 1)
    frames = np.array([
        np.max(np.abs(data[i * frame_len:(i + 1) * frame_len])) if i * frame_len + frame_len <= len(data) else 0.0
        for i in range(frame_count)
    ])
    silence_pct = float(np.mean(frames < 0.01)) * 100 if frame_count else 0.0
    gaps = []
    in_gap = False
    gap_start = 0
    for i, v in enumerate(frames):
        if v < 0.01 and not in_gap:
            in_gap, gap_start = True, i
        elif v >= 0.01 and in_gap:
            in_gap = False
            if (i - gap_start) * 0.05 >= 0.25:
                gaps.append(round((i - gap_start) * 0.05, 2))

    clipping_pct = float(np.mean(np.abs(data) > 0.99)) * 100

    abs_data = np.abs(data)
    above = np.where(abs_data > 0.01)[0]
    lead = above[0] / sr if above.size else 0.0
    trail = (len(data) - above[-1]) / sr if above.size else dur

    return {
        "sr": int(sr),
        "duration_s": round(dur, 2),
        "words": words,
        "wpm": round(words / dur * 60, 1) if dur > 0 else 0.0,
        "peak": round(float(np.max(np.abs(data))), 3),
        "rms": round(float(np.sqrt(np.mean(data ** 2))), 4),
        "median_f0": round(float(np.median(vals)), 1) if len(vals) else 0.0,
        "f0_p05": round(float(np.percentile(vals, 5)), 1) if len(vals) else 0.0,
        "f0_p95": round(float(np.percentile(vals, 95)), 1) if len(vals) else 0.0,
        "silence_pct": round(silence_pct, 1),
        "gaps_over_250ms": gaps,
        "clipping_pct": round(clipping_pct, 3),
        "lead_silence_s": round(lead, 2),
        "trail_silence_s": round(trail, 2),
    }


def main() -> None:
    manifest = json.load(open(sys.argv[1], encoding="utf-8"))
    out_dir = manifest["output_dir"]
    os.makedirs(out_dir, exist_ok=True)

    rows = []
    for preset in manifest["presets"]:
        ref_b64 = base64.b64encode(open(preset["reference_wav"], "rb").read()).decode()

        for test in manifest["tests"]:
            body = {
                "text": test["text"],
                "reference_wav": ref_b64,
                "reference_text": preset["transcript"],
                "cfg_value": preset["cfg_value"],
                "inference_timesteps": preset["inference_timesteps"],
                "speed": preset["speed"],
                "normalize_text": True,
            }

            result = synthesize(body)
            generated = f"E:/video-generator/local_ai/outputs/voxcpm2/{result['file']}"
            out_path = os.path.join(out_dir, f"{preset['slug']}__{test['id']}.wav")
            data, sr = sf.read(generated, dtype="float32")
            sf.write(out_path, data, sr, subtype="PCM_16")

            stats = analyze(out_path, test["text"])
            row = {
                "preset": preset["slug"],
                "label": preset["label"],
                "category": preset["category"],
                "target_f0": preset["target_f0"],
                "test": test["id"],
                "config": {
                    "cfg_value": preset["cfg_value"],
                    "inference_timesteps": preset["inference_timesteps"],
                    "speed": preset["speed"],
                },
                "service": {
                    "generation_ms": result["generation_ms"],
                    "peak_vram_mb": result["peak_vram_mb"],
                    "pace_stretch": result["pace_stretch"],
                    "raw_duration_ms": result["raw_duration_ms"],
                    "voice_conditioning": result["voice_conditioning"],
                    "http_roundtrip_ms": result["http_roundtrip_ms"],
                },
                "audio": stats,
                "wav_path": out_path,
            }
            rows.append(row)
            print(json.dumps({
                "preset": preset["slug"],
                "test": test["id"],
                "wpm": stats["wpm"],
                "f0": stats["median_f0"],
                "dur": stats["duration_s"],
                "gen_ms": result["generation_ms"],
                "vram": result["peak_vram_mb"],
                "stretch": result["pace_stretch"],
            }), flush=True)

    json.dump(rows, open(manifest["results_path"], "w", encoding="utf-8"), indent=1)
    print("results: " + manifest["results_path"])


main()
