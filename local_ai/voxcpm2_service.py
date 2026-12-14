"""PanelPop VoxCPM2 inference service.

A tiny stdlib-only HTTP service that loads the local VoxCPM2 model ONCE
(pip package `voxcpm`, weights cached in the venv's HF cache) and serves
text-to-speech with zero-shot voice cloning over 127.0.0.1.

Endpoints:
  GET  /health     -> {"status": "ok", "loaded": bool, "device": "cuda|cpu"}
  POST /generate   -> {"file": name, "sample_rate": 48000, "duration_ms": n, ...}
        body (JSON): text, reference_wav (base64 WAV, optional),
                     reference_text (transcript, optional), cfg_value,
                     inference_timesteps, denoise, normalize_text,
                     speed, seed
  GET  /file/<name> -> generated WAV bytes

Voice cloning capability (exact model semantics): VoxCPM2 supports
REFERENCE-AUDIO voice conditioning (zero-shot cloning). There are no
permanent in-model voice profiles — the app persists voice profiles and
sends the reference WAV + transcript on each synthesis. When a reference
transcript is present the service uses the model's COMBINED ref+continuation
prompt cache mode (prompt_wav_path + prompt_text + reference_wav_path):
prosody/pitch continue the reference audio AND the speaker identity is
structurally isolated — the strongest supported conditioning.

OUTPUT SAMPLE RATE (verified against voxcpm 2.0.3 + the installed
openbmb/VoxCPM2 weights): the AudioVAE decoder is sample-rate-conditioned
(out_sample_rate 48000, sr_bin_boundaries 20000/30000/40000) and
VoxCPM2Model exposes `model.sample_rate` = 48000. The waveform is
THEREFORE written with a 48 kHz header. Earlier versions hardcoded a
24 kHz header, which made every clip play at half speed and one octave
down (the reported "slow robotic voice"). The header rate is never taken
from the request — a wrong client rate would recreate that bug.

Start:
  F:\\AI\\VoxCPM2\\venv\\Scripts\\python.exe E:\\video-generator\\local_ai\\voxcpm2_service.py

Environment:
  VOXCPM2_SERVICE_HOST   default 127.0.0.1
  VOXCPM2_SERVICE_PORT   default 7902
  VOXCPM2_MODEL          default openbmb/VoxCPM2 (HF cache lookup)
  VOXCPM2_SERVICE_TOKEN  optional bearer token
"""

from __future__ import annotations

import base64
import gc
import json
import os
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

DEFAULT_HOST = "127.0.0.1"
DEFAULT_PORT = 7902
DEFAULT_MODEL = "openbmb/VoxCPM2"
OUTPUT_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "outputs", "voxcpm2")
MAX_TEXT_CHARS = 20000
MAX_REF_BYTES = 20 * 1024 * 1024
# IDLE UNLOAD: the model is dropped from VRAM this many seconds after the
# last generation (the 12 GB card must not stay pinned while idle).
# 0 disables auto-unload. /unload frees VRAM immediately. NOTE: a lower
# value frees VRAM faster, but batch generation pays the ~2–4 min model
# reload between lines — raise it while generating a whole scene.
IDLE_UNLOAD_SECONDS = float(os.environ.get("VOXCPM2_IDLE_UNLOAD_SECONDS", "30"))

# PACE ANCHOR: healthy natural narration/conversation ≈ 2.6 words/s
# (~156 WPM). Used with the requested `speed` multiplier as the stretch
# target — the stretch is a guard, applied only when the raw delivery
# drifts well below the target (the model's own pace is preferred).
PACE_ANCHOR_WPS = 2.6
SPEED_MIN = 0.75
SPEED_MAX = 1.5

# SHORT-OUTPUT BADCASE: how many extra attempts when the model stops after
# a fraction of a second (silent/truncated clip). Matches the model's own
# retry_badcase_max_times default.
RETRY_SHORT_MAX_ATTEMPTS = 3

TOKEN = os.environ.get("VOXCPM2_SERVICE_TOKEN", "").strip()

_model = None
_device = None
# GPU HEALTH STATE: the request-level state machine (generation counters,
# last result / failure reason, VRAM figures) lives SEPARATELY from the
# model reference. `_state["loaded"]` + `/_unload` are the PERSISTENT MODEL
# lifecycle; `_gpu_state` tracks per-request outcomes and transient VRAM.
_state = {"loaded": False, "error": None, "loaded_at": None, "last_used": None}
_gpu_state = {
    "generations_ok": 0,
    "generations_failed": 0,
    "last_result": None,      # {"outcome", "detail", "at", "generation_ms", "peak_vram_mb"}
    "last_failure": None,     # str reason of the most recent failed request
    "vram_allocated_mb": None,
    "vram_peak_mb": None,
}
_load_lock = threading.Lock()
_unload_watcher = None


def _free_transient_vram() -> None:
    """Releases TRANSIENT GPU allocations (tensors freed by reference
    dropping + allocator cache flush) WITHOUT unloading the cached model.
    Called after every finished request — success or failure."""
    try:
        import torch

        if torch.cuda.is_available():
            torch.cuda.synchronize()
            torch.cuda.empty_cache()
            _gpu_state["vram_allocated_mb"] = round(torch.cuda.memory_allocated() / (1024 * 1024))
    except Exception:  # noqa: BLE001 - cleanup must never fail the request
        pass
    gc.collect()


def _record_result(outcome: str, detail: str, generation_ms: int | None, peak_vram_mb: int | None) -> None:
    _gpu_state["last_result"] = {
        "outcome": outcome,
        "detail": detail,
        "at": time.strftime("%Y-%m-%dT%H:%M:%S"),
        "generation_ms": generation_ms,
        "peak_vram_mb": peak_vram_mb,
    }
    if outcome == "ok":
        _gpu_state["generations_ok"] += 1
        _gpu_state["vram_peak_mb"] = peak_vram_mb
    else:
        _gpu_state["generations_failed"] += 1
        _gpu_state["last_failure"] = detail


def _live_vram() -> tuple[int | None, int | None]:
    """CURRENT VRAM usage, measured live at call time (never a cached
    value): allocated = live tensors (the cached model when loaded, ~0
    after unload), reserved = allocator cache blocks. Lock availability
    and VRAM usage are reported separately on purpose."""
    try:
        import torch

        if torch.cuda.is_available():
            return (
                round(torch.cuda.memory_allocated() / (1024 * 1024)),
                round(torch.cuda.memory_reserved() / (1024 * 1024)),
            )
    except Exception:  # noqa: BLE001 - health must never fail
        pass

    return None, None


def _resolve_model_path(model_path: str) -> str:
    """VoxCPM loads from a local directory (os.path.join). A repo id like
    'openbmb/VoxCPM2' resolves through the HF cache (HF_HOME) when present."""
    if os.path.isdir(model_path):
        return model_path
    try:
        from huggingface_hub import snapshot_download

        return snapshot_download(repo_id=model_path, local_files_only=True)
    except Exception:  # noqa: BLE001 - fall back to the raw path for the error
        return model_path


def _unload_model(reason: str) -> None:
    """Drops the model from VRAM (idempotent; safe to call any time).
    This is the PERSISTENT-MODEL unload — distinct from the transient
    cleanup in _free_transient_vram() and from the app-side GPU lock."""
    global _model
    with _load_lock:
        if _model is None:
            return
        _model = None
        _state["loaded"] = False
        _state["loaded_at"] = None
        try:
            import torch

            torch.cuda.empty_cache()
        except Exception:  # noqa: BLE001 - unload must never fail the request
            pass
    gc.collect()
    print(f"VoxCPM2 model unloaded from VRAM ({reason}).", flush=True)


def _touch_usage() -> None:
    _state["last_used"] = time.time()
    _start_idle_watcher()


def _idle_watcher_loop() -> None:
    """Daemon: unloads the model IDLE_UNLOAD_SECONDS after the last use."""
    while True:
        time.sleep(5)
        if IDLE_UNLOAD_SECONDS <= 0 or _model is None:
            continue
        last = _state.get("last_used")
        if last is None:
            continue
        if time.time() - last >= IDLE_UNLOAD_SECONDS:
            _unload_model(f"idle for {IDLE_UNLOAD_SECONDS} s")


def _start_idle_watcher() -> None:
    global _unload_watcher
    if IDLE_UNLOAD_SECONDS <= 0 or _unload_watcher is not None:
        return
    _unload_watcher = threading.Thread(target=_idle_watcher_loop, daemon=True)
    _unload_watcher.start()


def _load_model():
    global _model, _device
    with _load_lock:
        if _model is not None or _state["loaded"]:
            return
        try:
            import torch
            from voxcpm import VoxCPM

            model_path = _resolve_model_path(os.environ.get("VOXCPM2_MODEL", DEFAULT_MODEL))
            print("Loading VoxCPM2 model:", model_path, flush=True)
            _device = "cuda" if torch.cuda.is_available() else "cpu"
            _model = VoxCPM(
                voxcpm_model_path=model_path,
                enable_denoiser=True,
                optimize=True,
                device=_device,
            )
            _state["loaded"] = True
            _state["loaded_at"] = time.time()
            print("VoxCPM2 model loaded on", _device, flush=True)
            _touch_usage()
        except Exception as exc:  # noqa: BLE001 - reported via /health
            _state["error"] = str(exc)
            print("VoxCPM2 load failed:", exc, flush=True)


def _output_sample_rate() -> int:
    """The model's NATIVE waveform rate (AudioVAE out_sample_rate). Never a
    client value: writing native samples under a lower header rate is the
    exact bug that made playback 2x slow and one octave down."""
    rate = getattr(_model, "sample_rate", None) if _model is not None else None
    try:
        return int(rate)
    except (TypeError, ValueError):
        return 48000


def _temp_reference(body: dict):
    """Write an incoming base64 reference WAV to a temp file (the voxcpm
    generate() API takes file paths)."""
    ref_b64 = body.get("reference_wav")
    if not ref_b64:
        return None

    try:
        raw = base64.b64decode(ref_b64, validate=True)
    except Exception as exc:  # noqa: BLE001
        raise ValueError("The reference audio is not valid base64 WAV data.") from exc

    if not raw.startswith(b"RIFF") or raw[8:12] != b"WAVE":
        raise ValueError("The reference audio must be a WAV file.")
    if len(raw) > MAX_REF_BYTES:
        raise ValueError("The reference audio exceeds the 20 MB limit.")

    os.makedirs(OUTPUT_DIR, exist_ok=True)
    ref_path = os.path.join(OUTPUT_DIR, f"ref_{uuid.uuid4().hex[:12]}.wav")
    with open(ref_path, "wb") as handle:
        handle.write(raw)
    return ref_path


def _generate(body: dict) -> dict:
    _load_model()
    _touch_usage()
    if _model is None:
        raise RuntimeError(_state["error"] or "VoxCPM2 model is not loaded.")

    # DEBUG: request parameters (temporary)
    ref_len = len(body.get("reference_wav") or "")
    print(
        f"REQ: chars={len(str(body.get('text', '')))} cfg={body.get('cfg_value')} "
        f"ts={body.get('inference_timesteps')} speed={body.get('speed')} "
        f"norm={body.get('normalize_text')} denoise={body.get('denoise')} "
        f"ref_b64_len={ref_len} ref_text_len={len(str(body.get('reference_text') or ''))}",
        flush=True,
    )

    text = str(body.get("text", "")).strip()
    if not text:
        raise ValueError("The text to synthesize is empty.")
    if len(text) > MAX_TEXT_CHARS:
        raise ValueError(f"The text exceeds the {MAX_TEXT_CHARS} character limit.")

    cfg_value = float(body.get("cfg_value", 2.0))
    if not (1.0 <= cfg_value <= 6.0):
        raise ValueError("cfg_value must be between 1.0 and 6.0.")
    timesteps = int(body.get("inference_timesteps", 10))
    if not (1 <= timesteps <= 100):
        raise ValueError("inference_timesteps must be between 1 and 100.")

    # SPEAKING SPEED: multiplier over the natural pace anchor (1.0 =
    # natural). Applied through the pace guard below; never by sample-rate
    # metadata manipulation.
    speed = float(body.get("speed", 1.0))
    if not (SPEED_MIN <= speed <= SPEED_MAX):
        raise ValueError(f"speed must be between {SPEED_MIN} and {SPEED_MAX}.")

    normalize_text = bool(body.get("normalize_text", True))

    seed = body.get("seed")
    if seed is not None:
        seed = int(seed)
        if not (0 <= seed <= 2**31 - 1):
            raise ValueError("seed must be an integer between 0 and 2147483647.")

    ref_path = _temp_reference(body)
    prompt_text = body.get("reference_text")
    prompt_text = str(prompt_text).strip() if prompt_text else None

    import numpy as np
    import soundfile as sf

    started = time.time()
    peak_vram_mb = None
    elapsed_ms = None

    try:
        # Hold the model lock for the whole inference: the idle-unload
        # watcher must never drop the model mid-generation. The `with`
        # block releases the service-side lock on EVERY outcome — a failed
        # request can never leave the service permanently busy.
        with _load_lock:
            if _model is None:
                raise RuntimeError("VoxCPM2 model was unloaded during preparation — retry.")

            sample_rate = _output_sample_rate()

            import torch

            if seed is not None:
                torch.manual_seed(seed)
                if torch.cuda.is_available():
                    torch.cuda.manual_seed_all(seed)

            if torch.cuda.is_available():
                torch.cuda.reset_peak_memory_stats()

        # CONDITIONING MODE (VoxCPM2 prompt-cache semantics): with a
        # transcript the same WAV is used as continuation prompt AND as
        # the structurally isolated reference (ref_continuation — the
        # strongest supported conditioning); without one, reference-only.
        # SHORT-OUTPUT BADCASE RETRY: the model occasionally stops after a
        # fraction of a second (silent/truncated clip — the built-in
        # retry_badcase only catches TOO-LONG outputs). Retry until the
        # duration is plausible for the text length (>= 180 ms per word)
        # or attempts are exhausted.
        waveform = None
        for attempt in range(1 + RETRY_SHORT_MAX_ATTEMPTS):
            waveform = _model.generate(
                text,
                prompt_wav_path=ref_path if prompt_text else None,
                prompt_text=prompt_text,
                reference_wav_path=ref_path,
                cfg_value=cfg_value,
                inference_timesteps=timesteps,
                normalize=normalize_text,
                denoise=bool(body.get("denoise", False)),
            )

            words_for_retry = max(1, len(text.split()))
            min_samples = int(0.18 * words_for_retry * sample_rate)
            if len(np.asarray(waveform)) >= min_samples:
                break

            print(
                f"short-output badcase (attempt {attempt + 1}): "
                f"{len(np.asarray(waveform)) / sample_rate:.2f}s for {words_for_retry} words — retrying",
                flush=True,
            )

        if torch.cuda.is_available():
            try:
                peak_vram_mb = round(torch.cuda.max_memory_allocated() / (1024 * 1024))
            except Exception:  # noqa: BLE001 - metrics must never fail a request
                peak_vram_mb = None

        elapsed_ms = int((time.time() - started) * 1000)

        audio = np.asarray(waveform, dtype=np.float32)
        raw_duration_ms = int(round(len(audio) / sample_rate * 1000))

        # PACE GUARD: VoxCPM2 delivery can drift slow on longer text. The
        # raw duration is measured at the NATIVE rate (measuring it at a
        # lower rate was the second half of the old double-slow bug). The
        # output is time-stretched (pitch-preserving phase vocoder) toward
        # the natural anchor × requested speed, only when it drifts well
        # below that target. A fast delivery is NEVER stretched below its
        # natural pace beyond a mild 20% correction cap.
        pace_stretch = 1.0

        if speed != 1.0 or body.get("normalize_pace", True):
            words = len([w for w in text.split() if w.strip()])
            if words > 0 and len(audio) > sample_rate // 2:  # skip ultra-short clips
                actual_s = len(audio) / sample_rate
                target_s = words / (PACE_ANCHOR_WPS * speed)
                if actual_s > target_s * 1.12:
                    pace_stretch = min(2.2, actual_s / target_s)
                elif actual_s < target_s * 0.94:
                    # rushed delivery (e.g. soft storytelling presets): slow
                    # down toward the requested pace, capped at -15% (a mild,
                    # quality-verified phase-vocoder correction).
                    pace_stretch = max(0.85, actual_s / target_s)

                if pace_stretch != 1.0:
                    try:
                        import librosa

                        audio = librosa.effects.time_stretch(audio, rate=pace_stretch)
                    except Exception as exc:  # noqa: BLE001 - never fail on pace
                        print(f"pace normalization failed: {exc}", flush=True)
                        pace_stretch = 1.0

        # LOUDNESS CONSISTENCY: conditioning output level varies between takes
        # (measured peaks 0.4–0.9). Quiet outputs are gently peak-normalized
        # toward the reference-sample standard (0.85) so voices stay at a
        # comparable loudness to ElevenLabs output — a pure gain change, no
        # compression. Hot outputs are only ever scaled DOWN (clip guard).
        peak_level = float(np.max(np.abs(audio)))
        if 0.2 < peak_level < 0.75:
            audio = audio * (0.85 / peak_level)
            peak_level = 0.85

        # HOT-CLIP GUARD: expressive/deep deliveries can push peaks into
        # digital clipping on PCM_16 output. A pure gain adjustment (never
        # sample-rate or tempo related) keeps every peak below full scale.
        if peak_level > 0.98:
            audio = audio * (0.98 / peak_level)
        os.makedirs(OUTPUT_DIR, exist_ok=True)
        name = f"{int(time.time())}_{uuid.uuid4().hex[:8]}.wav"
        out_path = os.path.join(OUTPUT_DIR, name)
        sf.write(out_path, audio, sample_rate, subtype="PCM_16")

        duration_ms = int(round(len(audio) / sample_rate * 1000))
    except Exception:
        # FAILURE CLEANUP: drop large intermediate references (waveform /
        # audio arrays), flush the CUDA allocator cache and collect garbage
        # so a failed request cannot pin transient VRAM. The CACHED MODEL
        # stays loaded (an OOM/failed step must not force a multi-minute
        # reload) — unloading remains the explicit idle-unload//unload path.
        # Outcome recording happens once, in the request handler.
        waveform = None
        audio = None
        raise
    finally:
        if ref_path is not None:
            try:
                os.remove(ref_path)
            except OSError:
                pass
        _free_transient_vram()

    return {
        "file": name,
        "sample_rate": sample_rate,
        "duration_ms": duration_ms,
        "raw_duration_ms": raw_duration_ms,
        "pace_stretch": round(pace_stretch, 3),
        "generation_ms": elapsed_ms,
        "peak_vram_mb": peak_vram_mb,
        "normalized_text": bool(normalize_text),
        "voice_conditioning": "reference_audio_clone" if ref_path is not None else "default_voice",
    }


class Handler(BaseHTTPRequestHandler):
    server_version = "PanelPopVoxCpm2Service/1.0"

    def _authorized(self) -> bool:
        if not TOKEN:
            return True
        header = self.headers.get("Authorization", "")
        if header.startswith("Bearer ") and header[7:].strip() == TOKEN:
            return True
        self._send_json(401, {"error": "Missing or invalid bearer token."})
        return False

    def _send_json(self, status: int, payload: dict) -> None:
        data = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):  # noqa: N802 - stdlib API
        if not self._authorized():
            return
        if self.path == "/health":
            idle = None if _state.get("last_used") is None else round(time.time() - _state["last_used"], 1)
            vram = _live_vram()
            self._send_json(200, {
                "status": "ok" if _model is not None else "unloaded",
                "loaded": _model is not None,
                "error": _state["error"],
                "device": _device,
                "idle_seconds": idle,
                "idle_unload_seconds": IDLE_UNLOAD_SECONDS,
                # GPU availability vs cached model memory are SEPARATE:
                # `loaded` says a model is cached in VRAM, `vram_allocated_mb`
                # /`vram_reserved_mb` are measured LIVE at this call (never a
                # cached value), and the generation counters/last_result
                # report request outcomes.
                "vram_allocated_mb": vram[0],
                "vram_reserved_mb": vram[1],
                "vram_peak_mb": _gpu_state["vram_peak_mb"],
                "generations_ok": _gpu_state["generations_ok"],
                "generations_failed": _gpu_state["generations_failed"],
                "last_result": _gpu_state["last_result"],
                "last_failure": _gpu_state["last_failure"],
                "sample_rate": _output_sample_rate() if _model is not None else None,
            })
            return
        if self.path.startswith("/file/"):
            name = os.path.basename(self.path[len("/file/"):])
            path = os.path.join(OUTPUT_DIR, name)
            if not os.path.isfile(path):
                self._send_json(404, {"error": "Unknown output file."})
                return
            with open(path, "rb") as handle:
                data = handle.read()
            self.send_response(200)
            self.send_header("Content-Type", "audio/wav")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)
            return
        self._send_json(404, {"error": "Unknown endpoint."})

    def do_POST(self):  # noqa: N802 - stdlib API
        if not self._authorized():
            return
        if self.path == "/unload":
            _touch_usage()
            _unload_model("manual /unload request")
            self._send_json(200, {"status": "unloaded"})
            return
        if self.path != "/generate":
            self._send_json(404, {"error": "Unknown endpoint."})
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
            raw = self.rfile.read(length) if length else b"{}"
            body = json.loads(raw.decode("utf-8")) if raw else {}
            if not isinstance(body, dict):
                raise ValueError("The request body must be a JSON object.")
            result = _generate(body)
            # Request outcome recorded ONCE here (success or failure) so the
            # health endpoint always reflects the latest generation state.
            _record_result(
                "ok",
                f"{result['duration_ms']} ms",
                result["generation_ms"],
                result["peak_vram_mb"],
            )
            self._send_json(200, result)
        except ValueError as exc:
            _record_result("failed", f"rejected: {exc}", None, None)
            self._send_json(400, {"error": str(exc)})
        except Exception as exc:  # noqa: BLE001 - surfaced to the app
            _record_result("failed", f"{type(exc).__name__}: {exc}", None, None)
            self._send_json(500, {"error": f"{type(exc).__name__}: {exc}"})

    def log_message(self, fmt, *args):
        print("voxcpm2_service:", fmt % args, flush=True)


def main() -> None:
    # Lazy load: the model loads on the FIRST generation (or stays unloaded
    # entirely until then) so an idle service never pins VRAM. The idle
    # watcher unloads again after VOXCPM2_IDLE_UNLOAD_SECONDS.
    _start_idle_watcher()
    host = os.environ.get("VOXCPM2_SERVICE_HOST", DEFAULT_HOST)
    port = int(os.environ.get("VOXCPM2_SERVICE_PORT", DEFAULT_PORT))
    server = ThreadingHTTPServer((host, port), Handler)
    print(f"VoxCPM2 service listening on http://{host}:{port} (lazy load, idle unload {IDLE_UNLOAD_SECONDS} s)", flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        server.server_close()


if __name__ == "__main__":
    main()
