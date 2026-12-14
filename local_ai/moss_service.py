"""PanelPop MOSS-Image-SFT inference service.

A tiny stdlib-only HTTP service that loads the local MOSS-Image-SFT diffusers
pipeline ONCE and serves image generation over 127.0.0.1. Production use —
Gradio was only for initial testing.

Endpoints:
  GET  /health              -> {"status": "ok", "loaded": bool, "gpu": name}
  POST /generate            -> {"file": name, "width": W, "height": H,
                                "generation_seconds": s}
       body (JSON): prompt, negative_prompt, width, height, steps,
                    guidance, num_images, seed
  GET  /file/<name>         -> the generated image bytes (PNG)

Only one generation runs at a time (a threading lock); the app's GPU
resource manager additionally serializes GPU jobs across providers.

Start (from the MOSS project directory, with its venv):
  F:\\AI\\MOSS\\venv\\Scripts\\python.exe E:\\video-generator\\local_ai\\moss_service.py

Environment:
  MOSS_SERVICE_HOST   bind host, default 127.0.0.1 (never expose publicly)
  MOSS_SERVICE_PORT   default 7901
  MOSS_MODEL_PATH     default F:\\AI\\MOSS\\models\\MOSS-Image-SFT
  MOSS_SERVICE_TOKEN  optional bearer token; required on every request when set
"""

from __future__ import annotations

import base64
import io
import json
import os
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, HTTPServer

DEFAULT_HOST = "127.0.0.1"
DEFAULT_PORT = 7901
DEFAULT_MODEL = r"F:\AI\MOSS\models\MOSS-Image-SFT"
OUTPUT_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "outputs", "moss")
MAX_PIXELS = 1536 * 1536
MAX_STEPS = 100

TOKEN = os.environ.get("MOSS_SERVICE_TOKEN", "").strip()

# IDLE UNLOAD: the pipeline is dropped from VRAM this many seconds
# without a generation (0 disables). /unload frees VRAM immediately.
IDLE_UNLOAD_SECONDS = float(os.environ.get("MOSS_IDLE_UNLOAD_SECONDS", "30"))

_state = {"loaded": False, "error": None, "last_used": None}
_load_lock = threading.Lock()
_generate_lock = threading.Lock()
_pipe = None
_unload_watcher = None


def _unload_pipeline(reason: str) -> None:
    """Drops the pipeline from VRAM (idempotent; safe to call any time)."""
    global _pipe
    with _load_lock:
        if _pipe is None:
            return
        _pipe = None
        _state["loaded"] = False
        try:
            import torch

            torch.cuda.empty_cache()
        except Exception:  # noqa: BLE001 - unload must never fail a request
            pass
    print(f"MOSS pipeline unloaded from VRAM ({reason}).", flush=True)


def _touch_usage() -> None:
    _state["last_used"] = time.time()
    _start_idle_watcher()


def _idle_watcher_loop() -> None:
    """Daemon: unloads the pipeline after IDLE_UNLOAD_SECONDS without use."""
    while True:
        time.sleep(5)
        if IDLE_UNLOAD_SECONDS <= 0 or _pipe is None:
            continue
        last = _state.get("last_used")
        if last is None:
            continue
        if time.time() - last >= IDLE_UNLOAD_SECONDS :
            _unload_pipeline(f"idle for {IDLE_UNLOAD_SECONDS} s")


def _start_idle_watcher() -> None:
    global _unload_watcher
    if IDLE_UNLOAD_SECONDS <= 0 or _unload_watcher is not None:
        return
    _unload_watcher = threading.Thread(target=_idle_watcher_loop, daemon=True)
    _unload_watcher.start()


def _load_pipeline():
    global _pipe
    with _load_lock:
        if _pipe is not None or _state["loaded"]:
            return
        try:
            import torch

            sys_path = os.path.dirname(os.path.abspath(__file__))
            # inference_runtime lives in the MOSS-Image repo checkout.
            import sys

            sys.path.insert(0, r"F:\AI\MOSS\MOSS-Image")
            from inference_runtime import load_pipeline, configure_pipeline

            model_path = os.environ.get("MOSS_MODEL_PATH", DEFAULT_MODEL)
            print("Loading MOSS-Image-SFT from", model_path, flush=True)
            pipe = load_pipeline(model_path, local_files_only=True)
            # VERIFIED on this machine (RTX 4070 / 12 GB): the "model" CPU
            # offload path crashes natively (access violation) inside the
            # denoise loop, while the repo's "hybrid" low-VRAM offload
            # (memory_offload.enable_hybrid_offload) generates reliably.
            offload = os.environ.get("MOSS_OFFLOAD_MODE", "hybrid")
            print("Configuring", offload, "offload...", flush=True)
            pipe = configure_pipeline(pipe, offload=offload, compile_transformer=False)
            _pipe = pipe
            _state["loaded"] = True
            print("MOSS pipeline loaded.", flush=True)
            _touch_usage()
        except Exception as exc:  # noqa: BLE001 - report to the health endpoint
            _state["error"] = str(exc)
            print("MOSS pipeline load failed:", exc, flush=True)


def _generate(body: dict) -> dict:
    _load_pipeline()
    _touch_usage()
    if _pipe is None:
        raise RuntimeError(_state["error"] or "MOSS pipeline is not loaded.")

    import torch

    torch.inference_mode()

    prompt = str(body.get("prompt", "")).strip()
    if not prompt:
        raise ValueError("The prompt is empty.")

    width = int(body.get("width", 1024))
    height = int(body.get("height", 1024))
    steps = int(body.get("steps", 30))
    guidance = float(body.get("guidance", 3.0))
    negative = str(body.get("negative_prompt", "") or "")
    num_images = max(1, min(4, int(body.get("num_images", 1))))
    seed = body.get("seed")
    if seed is not None:
        seed = int(seed)
    else:
        seed = int.from_bytes(os.urandom(4), "little") % (2**31)

    if width <= 0 or height <= 0 or width * height > MAX_PIXELS:
        raise ValueError(f"width*height must be positive and at most {MAX_PIXELS} pixels.")
    if not (1 <= steps <= MAX_STEPS):
        raise ValueError(f"steps must be between 1 and {MAX_STEPS}.")
    if not (1.0 <= guidance <= 10.0):
        raise ValueError("guidance must be between 1.0 and 10.0.")

    generator = torch.Generator("cuda").manual_seed(seed)

    started = time.time()
    with _generate_lock, torch.no_grad():
        # Read the pipeline reference under the generate lock: the idle
        # watcher must never drop it mid-generation (single-threaded server,
        # but the watcher runs on its own thread).
        pipe = _pipe
        if pipe is None:
            raise RuntimeError("MOSS pipeline was unloaded during preparation — retry.")
        result = pipe(
            prompt,
            height=height,
            width=width,
            num_inference_steps=steps,
            guidance_scale=guidance,
            negative_prompt=negative,
            num_images_per_prompt=num_images,
            generator=generator,
        )
    elapsed = round(time.time() - started, 2)

    # One PNG per image; return the LAST image in the main 'file' field plus
    # the complete list under 'files'.
    files = []
    os.makedirs(OUTPUT_DIR, exist_ok=True)
    for image in result.images:
        name = f"{int(time.time())}_{uuid.uuid4().hex[:8]}.png"
        image.save(os.path.join(OUTPUT_DIR, name))
        files.append(name)

    return {
        "file": files[-1],
        "files": files,
        "width": width,
        "height": height,
        "seed": seed,
        "generation_seconds": elapsed,
    }


class Handler(BaseHTTPRequestHandler):
    server_version = "PanelPopMossService/1.0"

    def _authorized(self) -> bool:
        if not TOKEN:
            return True
        header = self.headers.get("Authorization", "")
        if header.startswith("Bearer ") and header[7:].strip() == TOKEN:
            return True
        self._send_json(401, {"error": "Missing or invalid bearer token."})
        return False

    def _send_json(self, status: int, payload: dict) -> None:
        body = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):  # noqa: N802 - stdlib API
        if not self._authorized():
            return
        if self.path == "/health":
            import torch

            idle = None if _state.get("last_used") is None else round(time.time() - _state["last_used"], 1)

            payload = {
                "status": "ok" if _pipe is not None else "unloaded",
                "loaded": _pipe is not None,
                "error": _state["error"],
                "gpu": torch.cuda.get_device_name(0) if torch.cuda.is_available() else None,
                "cuda": torch.cuda.is_available(),
                "idle_seconds": idle,
                "idle_unload_seconds": IDLE_UNLOAD_SECONDS,
            }
            self._send_json(200, payload)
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
            self.send_header("Content-Type", "image/png")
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
            _unload_pipeline("manual /unload request")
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
            payload = _generate(body)
            self._send_json(200, payload)
        except ValueError as exc:
            self._send_json(400, {"error": str(exc)})
        except Exception as exc:  # noqa: BLE001 - surfaced to the app
            self._send_json(500, {"error": f"{type(exc).__name__}: {exc}"})

    def log_message(self, fmt, *args):  # silence default stderr noise
        print("moss_service:", fmt % args, flush=True)

    def handle_one_request(self):
        try:
            super().handle_one_request()
        except (BrokenPipeError, ConnectionResetError):
            # A client disconnect during a long generation must never kill
            # the service: the GPU work keeps running server-side.
            self.close_connection = True


def main() -> None:
    os.makedirs(OUTPUT_DIR, exist_ok=True)
    # Lazy load: the pipeline loads on the FIRST generation so an idle
    # service never pins VRAM; the idle watcher unloads again after
    # MOSS_IDLE_UNLOAD_SECONDS.
    _start_idle_watcher()
    host = os.environ.get("MOSS_SERVICE_HOST", DEFAULT_HOST)
    port = int(os.environ.get("MOSS_SERVICE_PORT", DEFAULT_PORT))
    # Single-threaded server: torch/CUDA inference always runs in the MAIN
    # thread (the native CUDA context is fragile in worker threads on
    # Windows). Requests are serialized — acceptable for one GPU.
    server = HTTPServer((host, port), Handler)
    server.daemon_threads = True
    print(f"MOSS service listening on http://{host}:{port}", flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        server.server_close()


if __name__ == "__main__":
    main()
