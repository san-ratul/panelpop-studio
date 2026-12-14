"""Generate the character preview line with the app's exact preset config
and analyze it: speech duration vs the spoken word count (the 'super slow
motion' measurement), spectral centroid, and leading silence."""
import json
import urllib.request

import librosa
import numpy as np
import soundfile as sf

BASE = "http://127.0.0.1:7902"
SAMPLE_TEXT = "Hi there! This is how I will sound in your cartoon. Let us go on an adventure!"
WORDS = len(SAMPLE_TEXT.split())

REF = r"E:\video-generator\storage\app\media\voxcpm2-presets\male-classic.wav"
REF_TEXT = "Hi there! I am your narrator, and I have a wonderful story for you today, so come in, sit down, and listen!"

# Reference sample itself: duration + word rate.
ref_data, ref_sr = sf.read(REF)
print(f"REFERENCE: {len(ref_data)/ref_sr:.2f}s for {len(REF_TEXT.split())} words "
      f"= {len(REF_TEXT.split()) / (len(ref_data)/ref_sr):.2f} words/s, sr={ref_sr}")

body = json.dumps({
    "text": SAMPLE_TEXT,
    "reference_wav": __import__("base64").b64encode(open(REF, "rb").read()).decode(),
    "reference_text": REF_TEXT,
    "cfg_value": 2.0,
    "inference_timesteps": 10,
}).encode()

req = urllib.request.Request(
    BASE + "/generate",
    data=body,
    headers={"Content-Type": "application/json"},
    method="POST",
)
result = json.loads(urllib.request.urlopen(req, timeout=600).read())
out = f"E:/video-generator/local_ai/outputs/voxcpm2/{result['file']}"
print(f"GENERATED: file={result['file']} duration_ms={result['duration_ms']} generation_ms={result['generation_ms']}")

data, sr = sf.read(out)
if data.ndim > 1:
    data = data.mean(axis=1)
dur = len(data) / sr
peak = float(np.max(np.abs(data)))
f0, _, _ = librosa.pyin(data, fmin=60, fmax=500, sr=sr, frame_length=1024)
vals = f0[~np.isnan(f0)]
centroid = float(np.mean(librosa.feature.spectral_centroid(y=data, sr=sr)))

# Leading/trailing silence.
abs_data = np.abs(data)
above = np.where(abs_data > 0.01)[0]
lead = above[0] / sr if above.size else 0
trail = (len(data) - above[-1]) / sr if above.size else dur

print(f"OUTPUT ANALYSIS:")
print(f"  duration: {dur:.2f}s for {WORDS} words = {WORDS / dur:.2f} words/s (healthy ~2.5-3.5, slow <1.5)")
print(f"  leading silence: {lead:.2f}s, trailing: {trail:.2f}s")
print(f"  peak amplitude: {peak:.3f}, median F0: {np.median(vals):.1f} Hz, spectral centroid: {centroid:.0f} Hz")
print(f"  sample rate: {sr} (playback-rate mismatch would sound slow+deep)")
