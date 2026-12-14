# Local AI services (MOSS / VoxCPM2 / ComfyUI / MuseTalk)

All local inference runs on this machine (Windows 11, RTX 4070 12 GB,
32 GB RAM) through tiny helper HTTP services bound to `127.0.0.1` only —
never exposed publicly. The Laravel app talks to them over loopback.

## Health check

```
php artisan localai:check
```

Reports MOSS, VoxCPM2, ComfyUI and MuseTalk reachability plus the GPU lock
status.

## 1. MOSS-Image-SFT (local image generation)

- Model: `F:\AI\MOSS\models\MOSS-Image-SFT` (diffusers custom pipeline)
- Python: `F:\AI\MOSS\venv` (PyTorch 2.11.0+cu128)

Start:

```
F:\AI\MOSS\venv\Scripts\python.exe E:\video-generator\local_ai\moss_service.py
```

- Endpoint `http://127.0.0.1:7901` (`/health`, `POST /generate`,
  `POST /unload`, `GET /file/<name>`).
- LAZY LOAD + IDLE UNLOAD: the pipeline loads on the first generation and
  is dropped from VRAM `MOSS_IDLE_UNLOAD_SECONDS` (default **30 s**) after
  the last one.
- VERIFIED: `offload="hybrid"` (the repo's low-VRAM memory-offload path) is
  required on this machine — the default `offload="model"` CPU-offload path
  crashes natively (access violation) inside the denoise loop. The service
  defaults to hybrid; override with `MOSS_OFFLOAD_MODE`.
- VERIFIED generation: 1024x1024, 30 steps ≈ 2:50 min; deterministic with a
  fixed seed. Non-1024 sizes are allowed by the pipeline config but only
  1024x1024 has been verified on this machine — treat other sizes as
  unverified.

## 2. VoxCPM2 (local TTS + zero-shot voice cloning)

- Model: `openbmb/VoxCPM2` weights cached at `F:\AI\VoxCPM2\huggingface`
- Python: `F:\AI\VoxCPM2\venv` (pip package `voxcpm` 2.0.3)

Start:

```
cmd /c "set HF_HOME=F:\AI\VoxCPM2\huggingface&& F:\AI\VoxCPM2\venv\Scripts\python.exe E:\video-generator\local_ai\voxcpm2_service.py"
```

Run exactly ONE instance — each loaded instance pins ~3 GB VRAM, and only
one can own port 7902.

- Endpoint `http://127.0.0.1:7902` (`/health`, `POST /generate`,
  `POST /unload`, `GET /file/<name>`).
- LAZY LOAD + IDLE UNLOAD: the model loads on the first generation and is
  dropped from VRAM `VOXCPM2_IDLE_UNLOAD_SECONDS` (default **30 s**) after
  the last one — idle VRAM is never pinned. Raise the value (e.g. 900)
  while generating a whole scene, or pay the ~2–4 min cold reload per line.
- OUTPUT SAMPLE RATE (verified): **48 kHz** — the AudioVAE decoder's
  `out_sample_rate` (`VoxCPM2Model.sample_rate`). Writing the native 48 kHz
  waveform under a lower header rate made every clip play at half speed
  and one octave down (the old "slow robotic voice" bug); the header rate
  is never taken from the request.
- PACE GUARD (verified): the raw delivery is measured at the native rate
  and time-stretched (pitch preserved, librosa) toward the natural anchor
  (~2.6 words/s) × the requested `speed` only when it drifts well below
  that target. The applied factor is reported as `pace_stretch`, the
  pre-stretch length as `raw_duration_ms`.
- SPEAKING SPEED: request-level `speed` (0.75–1.5; Studio presets 0.90 /
  1.00 / 1.10 / 1.20) applied through the pace guard — never by sample-rate
  metadata manipulation.
- VERIFIED synthesis: preset reference conditioning (ref+continuation
  prompt-cache mode with the transcript), 48 kHz WAV.
- VERIFIED zero-shot cloning: send `reference_wav` (base64 WAV) +
  `reference_text` (verbatim transcript). Capability honesty: this is
  REFERENCE-AUDIO VOICE CONDITIONING — the model keeps no permanent voice
  profiles; the app's Voice Studio stores the reference sample + transcript
  and re-conditions on every synthesis.
- GPU STATE REPORTING (verified): `/health` reports `vram_allocated_mb` /
  `vram_reserved_mb` measured LIVE (≈0 when the model is unloaded — actual
  VRAM freed, not just the app-side lock), `vram_peak_mb` of the last
  generation, and `generations_ok`/`generations_failed` +
  `last_result`/`last_failure` (every failed request is recorded; the
  cached model survives a failed request — transient tensors are dropped
  and the allocator cache flushed without forcing a reload).

## 3. ComfyUI + Wan 2.2 TI2V-5B (local image-to-video)

ComfyUI Desktop 0.48 is normally already running at
`http://127.0.0.1:8188` (`/system_stats`, `/prompt`, `/history/<id>`,
`/view`). Models: `F:\AI-Animation\Models` (diffusion/text_encoder/vae).

The app builds the API-format Wan 2.2 TI2V-5B graph itself
(`App\AI\Providers\ComfyUi\ComfyUiVideoProvider`).

- VERIFIED generation through the app's graph: 480x832 portrait
  (and 832x480 landscape), 49 frames @ 24 fps ≈ 2.04 s, KSampler
  uni_pc/simple, steps 20, cfg 5, ModelSamplingSD3 shift 8. Output lands in
  `F:\AI-Animation\Output\panelpop\…` and is retrieved via `/view`.
- Length constraint: frames must be 4n+1; longer scenes are held
  (hold-last-frame) by the render pipeline, not generated in one pass.

## 4. MuseTalk lip sync (NOT installed)

`MuseTalkLipSyncAdapter` + `local_ai/musetalk_service.py` are complete but
the model is not installed on this machine. To enable:

1. Install MuseTalk (Windows + CUDA build; ~6 GB VRAM) into its own venv.
2. Implement the two marked implementation points in
   `local_ai/musetalk_service.py` (model load + inference).
3. Set `MUSE_TALK_ENABLED=true` and start the service
   (`python E:\video-generator\local_ai\musetalk_service.py`, port 7903).

Until then the service refuses to start (it never fakes inference) and the
app reports lip sync as unavailable with an actionable message.

## GPU serialization

The 12 GB card cannot run two heavy models at once. All app-initiated MOSS,
Wan and VoxCPM2 (and lip-sync) inference goes through
`App\Services\Gpu\GpuResourceManager` — a database-cache lock that
serializes GPU jobs (wait up to 3600 s, TTL 1800 s so a crashed worker
cannot wedge the lock).

## Environment variables

| Key | Default | Meaning |
| --- | --- | --- |
| `MOSS_SERVICE_URL` | `http://127.0.0.1:7901` | MOSS helper service |
| `MOSS_ENABLED` | `true` | enable the local image provider |
| `MOSS_OFFLOAD_MODE` | `hybrid` | verified offload path |
| `VOXCPM2_SERVICE_URL` | `http://127.0.0.1:7902` | VoxCPM2 helper service |
| `VOXCPM2_ENABLED` | `true` | enable the local TTS provider |
| `COMFYUI_SERVICE_URL` | `http://127.0.0.1:8188` | ComfyUI API |
| `COMFYUI_ENABLED` | `true` | enable the local video provider |
| `COMFYUI_WAN_WIDTH/HEIGHT` | `832/480` | verified landscape frame |
| `MUSE_TALK_ENABLED` | `false` | lip sync adapter (needs install) |
| `LOCAL_AI_TOKEN` | *(empty)* | shared bearer token for the helper services |
| `LOCAL_AI_GPU_LOCK` | `true` | serialize GPU inference |
| `LOCAL_AI_TIMEOUT_SECONDS` | `600` | inference call timeout |

Never expose the helper services beyond loopback. If the machine is
reachable from a network, set `LOCAL_AI_TOKEN` and start the services with
the matching `MOSS_SERVICE_TOKEN` / `VOXCPM2_SERVICE_TOKEN` env vars.
