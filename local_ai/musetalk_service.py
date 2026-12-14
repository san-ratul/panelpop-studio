"""PanelPop MuseTalk lip-sync service (SCAFFOLD — model not installed).

Status (verified 2026-12-10): MuseTalk is NOT installed on this machine.
This scaffold defines the exact service protocol the app's
MuseTalkLipSyncAdapter expects, so installation is a drop-in: install
MuseTalk (Windows + CUDA, see .docs/LOCAL_AI_SETUP.md), implement the two
`process_video` internals, and start the service. The service REFUSES to
start while the musetalk package is absent — it never fakes inference.

Endpoints:
  GET  /health   -> {"status": "ok", "loaded": bool, "device": "cuda"}
  POST /process  -> {"file": name}
       body (JSON): video_disk, video_path, audio_disk, audio_path
       (absolute local paths resolved by the app; the service reads them)
  GET  /file/<name> -> lip-synced MP4 bytes

Start (after MuseTalk installation):
  python E:\\video-generator\\local_ai\\musetalk_service.py
Environment:
  MUSE_TALK_SERVICE_HOST  default 127.0.0.1
  MUSE_TALK_SERVICE_PORT  default 7903
"""

from __future__ import annotations

import json
import os
import time
import uuid
from http.server import BaseHTTPRequestHandler, HTTPServer

DEFAULT_HOST = "127.0.0.1"
DEFAULT_PORT = 7903
OUTPUT_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "outputs", "musetalk")

_model = None
_state = {"loaded": False, "error": None}


def _check_installed() -> bool:
    try:
        import musetalk  # noqa: F401
        return True
    except ImportError:
        return False


def _load_model():
    global _model
    if _model is not None or _state["loaded"]:
        return
    if not _check_installed():
        _state["error"] = (
            "MuseTalk is not installed. Install it (Windows + CUDA) per "
            ".docs/LOCAL_AI_SETUP.md, then restart this service."
        )
        raise RuntimeError(_state["error"])

    # --- IMPLEMENTATION POINT (after installation) --------------------
    # from musetalk.utils ... load the real-time inference model here and
    # store the pipeline in `_model`.
    raise NotImplementedError("Load MuseTalk here after installation.")


def _process_video(video_path: str, audio_path: str) -> str:
    """Runs lip sync on ONE video + ONE audio file, returns output path."""
    _load_model()
    if not os.path.isfile(video_path):
        raise ValueError("The video file does not exist.")
    if not os.path.isfile(audio_path):
        raise ValueError("The audio file does not exist.")

    # --- IMPLEMENTATION POINT (after installation) --------------------
    # Run MuseTalk real-time inference: video in, lip-synced video out
    # (same resolution/FPS; audio muxed from the input audio).
    raise NotImplementedError("Run MuseTalk inference here after installation.")


class Handler(BaseHTTPRequestHandler):
    server_version = "PanelPopMuseTalkService/0.1"

    def _send_json(self, status: int, payload: dict) -> None:
        data = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):  # noqa: N802
        if self.path == "/health":
            installed = _check_installed()
            self._send_json(200, {
                "status": "ok" if _model is not None else "not_ready",
                "loaded": _model is not None,
                "installed": installed,
                "error": _state["error"],
                "device": "cuda" if installed else None,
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
            self.send_header("Content-Type", "video/mp4")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)
            return
        self._send_json(404, {"error": "Unknown endpoint."})

    def do_POST(self):  # noqa: N802
        if self.path != "/process":
            self._send_json(404, {"error": "Unknown endpoint."})
            return
        try:
            _load_model()
            length = int(self.headers.get("Content-Length", "0"))
            body = json.loads(self.rfile.read(length).decode("utf-8")) if length else {}
            out_path = _process_video(
                str(body.get("video_path", "")),
                str(body.get("audio_path", "")),
            )
            os.makedirs(OUTPUT_DIR, exist_ok=True)
            name = f"{int(time.time())}_{uuid.uuid4().hex[:8]}.mp4"
            os.replace(out_path, os.path.join(OUTPUT_DIR, name))
            self._send_json(200, {"file": name})
        except NotImplementedError as exc:
            self._send_json(501, {"error": str(exc)})
        except ValueError as exc:
            self._send_json(400, {"error": str(exc)})
        except Exception as exc:  # noqa: BLE001
            self._send_json(500, {"error": f"{type(exc).__name__}: {exc}"})

    def log_message(self, fmt, *args):
        print("musetalk_service:", fmt % args, flush=True)


def main() -> None:
    if not _check_installed():
        print(
            "MuseTalk is NOT installed — this service would only fake inference, so it refuses to start. "
            "Install MuseTalk per .docs/LOCAL_AI_SETUP.md and restart.",
            flush=True,
        )
        raise SystemExit(2)
    host = os.environ.get("MUSE_TALK_SERVICE_HOST", DEFAULT_HOST)
    port = int(os.environ.get("MUSE_TALK_SERVICE_PORT", DEFAULT_PORT))
    server = HTTPServer((host, port), Handler)
    print(f"MuseTalk service listening on http://{host}:{port}", flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        server.server_close()


if __name__ == "__main__":
    main()
