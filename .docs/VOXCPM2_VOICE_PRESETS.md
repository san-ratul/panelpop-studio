# VoxCPM2 voice presets — natural speech optimization + 10 built-in voices

> Latest refinement (2026-12-13, night): **all three MALE presets reworked
> with every female/child reference hash-protected** — see section 0d.
> CRITICAL FINDING: time-stretched REFERENCE audio breaks the model's
> ref_continuation encoder (deterministic silent output) — reference
> samples are now installed WITHOUT any stretching, and the service
> retries short/silent badcases the model itself does not catch.

> Status: verified against the installed voxcpm 2.0.3 package and the
> `openbmb/VoxCPM2` weights on the RTX 4070 workstation (latest full
> re-verification: 2026-12-13). Benchmark WAVs:
> `storage/app/media/voxcpm2-benchmarks/` — generated with the exact
> production request shape (reference WAV + transcript + cfg/timesteps/
> speed) through the running helper service.

## 0b. Quality gates: Female Soft and Male Natural (2026-12-13)

**Complaint investigated**: "Female Soft sounds masculine, robotic."

**Pipeline EXONERATED by raw-vs-final isolation**: the same raw model take
processed through the production chain (librosa stretch + hot-clip gain)
showed NO quality damage — voiced-frame spectral flatness 0.0008 →
0.0006–0.0007 (unchanged/better), jitter unchanged, F0 unchanged. The
"robotic" quality did not come from post-processing.

**TRUE ROOT CAUSE**: the old female-soft reference sample was F0 173.7 Hz
(bottom edge of the female band, overlapping male range) — produced by
shifting an ambiguous/low take down 5 semitones. Conditioning inherits the
reference voice, so the output read as masculine. New candidates via the
model's NATIVE voice-design control (description prefixes — genuinely
feminine timbre, not pitch shifting):

| Candidate | Strategy | F0 | Flatness | Verdict |
|---|---|---:|---:|---|
| C1 | VD warm woman 30s | 207.7 Hz | 0.0327 | feminine but buzzy |
| C2 | VD kind young woman sweet | 326.0 Hz | 0.0215 | feminine, high |
| C3 | unconditioned random | 345.3 Hz | 0.0009 | clean but monotone (4.7 st) |
| C4 | VD mother bedtime "warm low" | 162.0 Hz | 0.0157 | **rejected — masculine-risk range** |
| **C5** | VD soft-spoken young woman | **244.2 Hz** | **0.0103** | **SELECTED** |

**ElevenLabs same-script comparison** (configured provider, voice
"Vivian - Soft", one paid generation as the brief requires):

| Metric | VoxCPM2 (production gate) | ElevenLabs Vivian-Soft |
|---|---|---|
| F0 | 237.2 Hz | 241.4 Hz |
| Pace | 132.6 WPM | 125.5 WPM |
| Peak / RMS | 0.85 / 0.157 | 0.83 / 0.110 |
| Clipping | 0 % | 0 % |
| Rate | 48 kHz | 44.1 kHz |

Pitch band matches within 4 Hz; both inside the relaxed 115–135 WPM band
(mine ~6 % faster); loudness aligned. Human listening remains the final
arbiter — no naturalness score is claimed beyond these measurements.

**Pace-guard fix found by the gate**: the old fast-branch dead zone (only
corrected below 80 % of target pace) left soft narration at ~151 WPM.
Tightened to 94 % with a 0.85 floor (mild, quality-verified stretch):
Female Soft now lands 132–156 WPM across texts.

**Loudness normalization added**: conditioning output peaks varied
0.4–0.9; quiet outputs are now peak-normalized toward 0.85 (pure gain, no
compression) so local voices stay at a comparable loudness to ElevenLabs.

**Male Natural gate**: five candidates (voice design + unconditioned).
Selected take: F0 125.7 Hz (clearly masculine), flatness 0.0110; production
gate: **F0 121 Hz, 156 WPM** (center of the 135–165 conversational band),
peak 0.85, zero clipping.

**Storage incident**: the preset/benchmark directories were externally
deleted between sessions (empty `voxcpm2/` left). All 10 references were
regenerated; the seed now creates category directories, follows per-preset
provenance strategies (voice-design prefixes for female/child presets —
never a male-timbre take shifted up — and style-controlled cloning for
male-expressive from the male-natural reference), stores each take at a
UNIQUE path (fixing a latent bug where the "best take" manifest pointed at
the last take's audio), and caps pyin fmax at 400 Hz to avoid harmonic
misreads.

**VoiceStudio.sh (benchmark app) findings**: open-source desktop app
(github.com/debpalash/VoiceStudio), **AGPL-3.0** for the free app with a
paid Pro licence for commercial terms; its v0.5.0 engine matrix lists 16
engines — VoxCPM2, CosyVoice 3, MOSS-TTS, OmniVoice, GPT-SoVITS, MLX-Audio
etc. — and its own docs state the app licence does NOT replace upstream
model rights (commercial use/redistribution are separate scopes, partly
"not verified" in their model-license registry). PanelPop must not bundle
its AGPL code for a commercial SaaS; using VoxCPM2 directly (Apache-2.0)
stays the licensing-safe choice.

## 0c. Female preset refinement (Female Soft protected, 2026-12-13)

**Female Soft is the accepted baseline and is protected** — its reference
sample (SHA-256 `cc8d640cb5960e4136c20413f867b416d919a4ca30561d906e87cc0bf
9ffa05a`), config (f0 244 / speed 0.85 / cfg 2.2 / ts 10, voice-design
take) and pipeline handling were verified byte-identical after the rework.

**Diagnosis (robust praat-parselmouth F0 — the earlier pyin measurements
suffered harmonic locks):**

- The old female-bright sample's pitch was actually FINE (~238 Hz) — the
  problem was its PROVENANCE: a take measured ~342 Hz (pyin) shifted down
  **-6 semitones** to reach the target. A 6-st shift thickens/darkens the
  timbre → processed, unnatural "bright" voice.
- The old female-natural sample (196 Hz) carried the highest voiced
  flatness of all female presets (0.0285 — buzzy proxy) and a flat-ish
  delivery from the "thirties warm" description take.

**Candidates (voice-design, measured with Praat, target WITHOUT shifts):**

| Bright | F0 | range | voiced-flat | WPM |
|---|---:|---:|---:|---:|
| B1 | 284.8 | 11.2 | 0.0017 | 183 |
| B2 | 271.9 | 11.0 | 0.0010 | 160 |
| **B3 → SELECTED** | **269.9** | **12.2** | **0.0012** | **180** |
| B4 | 273.7 | 9.4 | 0.0022 | 205 (too fast) |

| Natural | F0 | range | voiced-flat | WPM |
|---|---:|---:|---:|---:|
| N1 | 172.8 | 7.2 | 0.0007 | 177 (low-risk) |
| N2 | 189.0 | 4.5 | 0.0017 | 174 (monotone) |
| N3 | 213.1 | 10.1 | 0.0005 | 199 |
| N4 | 157.3 | 9.2 | 0.0009 | 152 (low-risk) |
| **N5 → SELECTED** | **218.4** | **10.2** | **0.0011** | **171** |
| N6 | 138.5 | 7.3 | 0.0004 | 191 (rejected — masculine range) |
| N7 | 161.1 | 5.3 | 0.0000 | 168 (low-risk) |

**Installed (zero pitch shifts)**: bright = B3 (F0 269.9 Hz, prefix
"(A friendly woman in her late twenties with a bright, warm voice at a
moderate pitch)", cfg 1.7, speed 1.0); natural = N5 (F0 218.4 Hz, prefix
"(An adult woman speaking naturally with a warm, relaxed, moderately
pitched conversational voice)", cfg 2.0, speed 0.95).

**Production gates (identical test text, final WAV):** bright **F0
270.8 Hz, 174 WPM** vs natural **F0 223 Hz, 160 WPM** — a 4.1-semitone
identity gap plus pace/energy separation on the same script; voiced
flatness 0.0008 both; zero clipping; loudness-aligned (0.75–0.87 peaks).
Raw-vs-final audit for natural: voiced flatness 0.0007 → 0.0006, F0
stable within take variance — the processing pipeline does not damage
these voices.

All three female voices are independent voice-design identities (244 /
270 / 218 Hz) with different transcripts, cfg and speed — none is a
pitch-shifted copy of another.

## 0d. Male preset refinement (female/child voices protected, 2026-12-13)

**Protection baseline**: all seven female/child reference samples were
SHA-256-hashed before the work and verified unchanged after
(`kilo_female_baseline.json`; female-soft `cc8d640c…` re-confirmed).

**Diagnosis of the existing male samples (Praat F0 + spectral analysis):**

| Sample | F0 | Range | Weakness |
|---|---:|---:|---|
| male-natural | 130.3 Hz | 9.4 st | pitch fine but monotone-leaning, generic delivery (old measured take, no voice-design identity) |
| male-cinematic | 98.2 Hz | 18.2 st | deep ✓ but erratic pitch excursions (p95 205 Hz — unstable identity); over-stretched output pace |
| male-expressive | 140.2 Hz | 13.0 st | quiet reference (peak 0.62 — installed before loudness normalization), inconsistent identity (style-controlled clone) |

**CRITICAL PIPELINE FINDING** (root-caused during the gate): the seed's
pace-compression step (librosa time-stretch on REFERENCE samples) breaks
the model's ref_continuation encoder — measured: a compressed reference
produced DETERMINISTIC silent ~1.1 s output (4/4 attempts) while the same
take UNCOMPRESSED synthesized normally (10.0 s). The model's own
`retry_badcase` only catches too-LONG outputs, so silent failures slipped
through. Fixes:

1. Reference samples are installed with peak normalization + (small) pitch
   shift ONLY — **no time-stretching**. Reference pace stays natural;
   synthesis pace is corrected by the service's pace guard, which
   stretches the OUTPUT (verified safe) — never the conditioning audio.
2. The service retries SHORT/SILENT badcases: output below 180 ms/word
   triggers up to 3 extra generation attempts
   (`RETRY_SHORT_MAX_ATTEMPTS`).

**Candidates (required test script, Praat-measured, no shifts):**

| Natural | F0 | range | verdict |
|---|---:|---:|---|
| MN1 | 207.4 | 14.9 | too high (feminine band) |
| MN2 | 165.8 | 14.6 | borderline, very quiet take |
| MN3 | 249.0 | 20.3 | feminine |
| **MN4 → SELECTED** | **119.2** | **14.7** | clearly masculine, natural |

| Cinematic | F0 | range | verdict |
|---|---:|---:|---|
| **MC1 → SELECTED** | **102.3** | **13.9** | deep, warm, deliberate pacing |
| MC2 | 109.8 | 11.2 | cleanest (0.0002) but brisk — less "deliberate" |
| MC3 | 244.3 | 13.2 | feminine (rejected) |
| MC4 | 121.4 | 18.1 | erratic |

| Expressive | F0 | range | verdict |
|---|---:|---:|---|
| ME1 | 235.9 | 12.6 | too high |
| ME2 | 228.1 | 12.8 | too high |
| ME3 | 258.2 | 10.0 | too high |
| **ME4 → SELECTED** | **152.5** | **18.6** | masculine + most dynamic + cleanest (0.0004) |

**Installed (zero shifts, raw takes, peak 0.85)**: natural 119.2 Hz
(prefix "(A man in his forties speaking naturally…)"), cinematic 102.3 Hz
(prefix "(A mature male narrator with a deep, rich, resonant voice,
speaking with calm authority)"), expressive 152.5 Hz (prefix "(An
enthusiastic man sharing an adventure…)"). All three config transcripts
updated to the verbatim spoken text (the required test script) —
transcript-audio mismatch would misalign conditioning.

**Production gates (final WAV, same test script)**: natural F0 111.8 Hz /
156 WPM / peak 0.85; cinematic F0 103.1 Hz / 148 WPM / 0.75; expressive
F0 149.9 Hz / 171 WPM / 0.85 — zero clipping, VRAM 5.85–6.04 GB,
generation 10.0–15.5 s. Raw-vs-final: pace-guard stretches (1.16–1.38×)
verified quality-safe (voiced flatness unchanged); silent-badcases now
retried automatically (the gate set contains no silent outputs).

## 0e. Child Boy reference-video matching (2026-12-13, final)

The user supplied TWO reference videos. Video 1
(`2026-12-14 00-09-05.mp4`, child voice bursts 6.0–7.5 s inside adult
speech, median ~330 Hz in a 0.6 s pure span). Video 2
(`2026-12-14 00-27-52.mp4`) — "more clear" per the user — contains
**4.25 s of continuous clean child speech** (1.75–6.0 s, 86.5 % speech
coverage, voiced flatness 0.0):

| Video 2 reference (measured, Praat) | value |
|---|---|
| F0 median (whole region) | 449.1 Hz (excited) |
| F0 median (purest span 4.0–6.0 s) | 433.9 Hz |
| p05–p95 (purest span) | 317–587 Hz |
| Formants F1/F2/F3 | 789 / 1746 / 3008 Hz |
| Spectral centroid | 1533 Hz |
| Delivery | lively (~141 energy bursts in 4.25 s) |

Perceived identity: a young excited boy (~5–7 years). NOT used for
conditioning/cloning (the brief forbids identity impersonation) — used as
the measured design target.

**Candidate rounds against this target** (10 takes, Praat-measured):
age-5 descriptions produced 153–511 Hz spread; selection by band + clean
delivery: playful **NP2** (510.7 Hz, flat 0.0007) proved too high after
synthesis drift (outputs 544–557 Hz); the calm-state take **RG1**
(363.9 Hz, flat 0.0011) proved ideal — the excited playful scripts
synthesize at **~450 Hz (exact reference match)** and the calm gentle
scripts at **~373 Hz** (the same boy's calm state).

**Installed (SHARED SPEAKER IDENTITY)**: both presets use the SAME
reference take RG1 (peak-normalized, no shift, no stretch). Delivery
separates them:

| | Gentle (speed 0.9, calm scripts) | Playful (speed 1.05, excited scripts) |
|---|---|---|
| Output F0 | 372.6 Hz | 450.0 Hz (reference match) |
| Range | 12.5 st | 15.1 st |
| WPM | 151.8 | 188.4 |
| voiced-flat | 0.0005 | 0.0011 |
| clipping | 0 % | 0 % |

Both voices hold one speaker identity (the F0 spread matches natural
excitement dynamics, not two children). Generation 7.3–11.9 s, VRAM
5.76–5.82 GB. Files: `reference_video/` analysis artifacts +
`gate_gentle_ref/`, `gate_playful_ref2/` candidate sets +
`gate_boys_final/*_REF2.wav` production WAVs for the listening pass.

## 0f. Child Boy identity correction (2026-12-13)

**Review failures**: boy-gentle read as a child GIRL (its "sweet little
boy reading to a teddy bear" take at 247 Hz had a soft feminine-leaning
timbre); boy-playful read cartoonish (280 Hz + 12.9 st range + excited
script = overacting). Different causes, different fixes.

**Voice-cue experiment (documented)**: "husky/boyish" descriptions
overcorrect — they pulled takes into the ADULT band (126.5–157.8 Hz,
rejected). The working cue structure is: explicit age ("about eight years
old") + "clear boyish voice" + delivery modifier ("excited but natural" /
"telling a story calmly and gently").

**Round-2 candidates (required scripts, Praat-measured, installed RAW):**

| Playful | F0 | range | WPM | verdict |
|---|---:|---:|---:|---|
| PB1 | 213.9 | 14.8 | 180 | low-child, very dynamic |
| PB2 | 264.2 | 15.1 | 200 | buzzy + rushed |
| PB3 | 314.0 | 11.2 | 214 | squeaky risk |
| **PB4 → SELECTED** | **247.9** | **11.6** | **145.2** | boy band, natural pace |

| Gentle | F0 | range | WPM | verdict |
|---|---:|---:|---:|---|
| GB1 | 126.5 | 8.2 | 191.5 | ADULT band (rejected) |
| GB2 | 157.8 | 6.4 | 130.4 | adult band + monotone (rejected) |
| GB3 | 157.1 | 15.3 | 160.7 | adult band (rejected) |
| GB4 | 144.8 | 13.4 | 150.0 | adult band (rejected) |
| **GC1 → SELECTED (round 3)** | **223.6** | **10.0** | **173.1 raw** | lowest genuine child-band masculine take |

**Installed**: playful = PB4 (prefix "(A boy about eight years old with a
clear boyish voice, excited but natural)", f0 248, speed 1.05); gentle =
GC1 (prefix "(A boy about eight years old with a clear boyish voice,
telling a story calmly and gently)", f0 224, speed 0.9). Transcripts =
the verbatim required scripts.

**Production gates (corrected WAVs)**: playful F0 241.2 Hz / 177 WPM /
range 11.7 st / flat 0.001 / 0 % clip (stretch 1.183); gentle F0 230.9 Hz
/ 148 WPM / range 8.6 st / flat 0.0028 / 0 % clip (stretch 0.85 floor).
Both hold the masculine child band through synthesis; separated by energy
profile (11.7 vs 8.6 st, 178 vs 148 WPM). VRAM 5.76–5.82 GB. The human
listening pass over `gate_boy_playful2/`, `gate_boy_gentle3/`,
`gate_boys_final/*_CORRECTED.wav` remains the acceptance step.


**Approved-voice protection**: all six adult references hash-verified
UNCHANGED after the work (male-natural `25ab53d0…`, cinematic
`d5f80cc3…`, expressive `094593a3…`, female-soft `cc8d640c…`, bright
`801dc6bc…`, natural `efecc57a…`).

## 0g. Child Boy voice development (approved adults frozen, 2026-12-13)

**Model child-voice capability (documented honestly)**: VoxCPM2 voice
design DOES produce child-band voices natively (measured 241–342 Hz from
age-anchored description prefixes) — childlike identity comes from the
model's synthetic voice, never a real child recording (no licensed child
sample is available locally and cloning real children requires guardian
consent). Failure modes observed and rejected: takes landing at 147 Hz
(adult band), monotone takes (range < 5 st), squeaky-high takes (>330 Hz
with fast pace).

**Candidates (required scripts, Praat-measured, installed RAW — zero
shifts):**

| Playful | F0 | range | voiced-flat | WPM | verdict |
|---|---:|---:|---:|---:|---|
| **P1 → SELECTED** | **280.1** | **12.9** | **0.0003** | **155.7** | child band, natural energy, cleanest |
| P2 | 332.0 | 10.5 | 0.0028 | 144.7 | higher band |
| P3 | 342.1 | 14.3 | 0.0003 | 201.2 | too high + rushed |
| P4 | 304.7 | 11.0 | 0.0009 | 165.0 | strong runner-up |

| Gentle | F0 | range | voiced-flat | WPM | verdict |
|---|---:|---:|---:|---:|---|
| G1 | 331.3 | 9.9 | 0.0025 | 137.5 | higher child band |
| G2 | 241.4 | 3.9 | 0.0041 | 154.7 | monotone (rejected) |
| G3 | 147.3 | 14.7 | 0.0025 | 182.0 | adult band (rejected) |
| **G4 → SELECTED** | **247.2** | **11.5** | **0.0018** | **126.3** | gentlest pace, clear child band |

**Installed**: playful = P1 (prefix "(A little boy, about six years old,
with a bright, playful, moderately pitched childlike voice)", cfg 1.8,
speed 1.05); gentle = G4 (prefix "(A sweet little boy reading a story to
his teddy bear, speaking softly and clearly)", cfg 2.1, speed 0.9). Both
transcripts = the verbatim required scripts. Distinct identities: 280 vs
247 Hz (~3.4 st) with different energy profiles.

**Production gates**: playful F0 300.4 Hz / 151 WPM / flat 0.0002 / peak
0.91 / zero clipping, no stretch; gentle F0 247.6 Hz / 132 WPM / flat
0.0015 / peak 0.97 (clip-guard capped) / zero clipping, no stretch.
Generation 8.5–15.7 s, VRAM 5.77–6.05 GB. Listening pass over
`gate_boy_playful/` + `gate_boy_gentle/` remains the human acceptance
step.

## 0h. Male Natural final refinement (young-adult identity, 2026-12-13)

Listening review APPROVED Male Cinematic and Male Expressive (frozen,
hash-verified unchanged); Male Natural was still too mature. Diagnosis:
the previous take used a "man in his forties" description at F0 119.2 Hz
— mature identity by design, not by defect.

Seven young-adult candidates were generated with the required script
(round 1: unanchored descriptions all skewed high 153–304 Hz — the model
reads "young" as higher pitch; round 2 with explicit pitch anchors).
**Selected Y7**: prefix "(A young professional man in his mid-twenties,
speaking naturally with a relaxed, medium-pitched voice)" — F0 131.9 Hz
(young-adult masculine band from the model's own identity, NOT a pitch
shift), lively 10.8 st range, installed raw with peak normalization only.

**Production gate** (same script): F0 129.1 Hz, 12.5 st range, ~195 WPM
(energetic; the pace guard's 0.85 slow-down floor capped the correction
of the naturally brisk take), peak 0.85, zero clipping, 48 kHz.
Raw-vs-final: output stretch 0.85 floor — quality verified safe band.
Candidate WAVs kept in `gate_mnatural_young/` for the listening pass.

## 0i. Child Girl voice development (reference-video matched, final category)

Reference video 6-12-14 01-13-52.mp4\ (8.3 s, verified present) —
child-girl speech spans 1.0–6.0 s continuously; core span 1.5–5.5 s
analyzed: **F0 median 532.5 Hz (p05–p95 426–691, min 312 / max 825),
formants F1/F2/F3 = 873/1822/3060 Hz, centroid 1556 Hz, 100 % speech
coverage, voiced flatness 0.0** — a very young girl (bright, lively,
connected delivery). Reference preserved in
eference_video/girl_ref_*.wav\ + \girl_ref_analysis.json\; used as the
measured design target only (no identity cloning).

**Candidates (10, required scripts, Praat-measured, installed RAW):**

| Playful | F0 | range | voiced-flat | WPM | verdict |
|---|---:|---:|---:|---:|---|
| **GP1 → SELECTED (shared take)** | **541.6** | **13.3** | **0.0004** | **161.6** | near-exact reference match |
| GP2 | 517.9 | 15.1 | 0.0003 | 176.9 | strong |
| GP3 | 208.1 | 17.1 | 0.0001 | 173.6 | adult band (rejected) |
| GP4 | 536.7 | 11.7 | 0.0009 | 161.6 | strong |
| GP5 | 438.6 | 15.7 | 0.0 | 156.3 | slightly low |

| Gentle | F0 | range | voiced-flat | WPM | verdict |
|---|---:|---:|---:|---:|---|
| GG1 | 333.7 | 13.6 | 0.0007 | 162.3 | low vs reference |
| GG2 | 292.1 | 10.2 | 0.0009 | 172.6 | low |
| GG3 | 213.6 | 11.0 | 0.0003 | 153.2 | adult band (rejected) |
| GG4 | 378.9 | 7.8 | 0.0005 | 151.0 | monotone-ish |
| GG5 | 258.8 | 7.9 | 0.0006 | 151.0 | low |

**SHARED SPEAKER IDENTITY** (same rule as the boys): both presets use the
SAME reference take GP1; the transcripts carry the reference audio's
VERBATIM text (a mismatched reference_text produced deterministic silent
output — root-caused during the gates and fixed in all four child
presets). Delivery separates the presets: playful speed 1.05 + the
playful script; gentle speed 0.9 + the calm script.

**Production gates (final WAVs, \gate_girls_final/*_REFMATCHED.wav\)**:
playful F0 593.8 Hz / 164 WPM / range 9.5 st / flat 0.0003 / 0 % clip;
gentle F0 550.0 Hz / 157 WPM / range 11.9 st / flat 0.0005 / 0 % clip —
both inside the reference girl\'s band (426–691 Hz), one speaker identity
(1.2 st delivery spread), no stretch instability. Generation 9.2–11.1 s,
VRAM 5.80 GB. The human listening pass remains the acceptance step.


## 0j. Child Girl speech-clarity correction (2026-12-14)

Review of \girl-gentle(2).wav\ / \girl-playful(2).wav\ found unclear,
partially distorted speech. Objective diagnosis (Praat): **shimmer 14.9
percent (playful) / 15.2 percent (gentle) vs 10.2 percent in the
reference take** — amplitude instability — with output F0 drifting 3+
semitones above the take. Root causes isolated by controlled testing:

1. \inference_timesteps 10\ under-refines this high-pitch voice — raising
   to **16** measurably stabilizes output.
2. **The 0.85 slow-down stretch** (pace guard) measurably degrades
   shimmer on this voice (raw 8.1-11.7 percent -> stretched 14.6-15.4
   percent) — the gentle preset was racing into that branch because its
   calm scripts synthesize fast.

**Fixes (preset-level only — no shared settings touched):** both girl
presets now run \inference_timesteps 16\, \cfg 2.0\; gentle runs
\speed 1.0\ (the calm personality comes from the gentle script, not from
slowing audio down — identity and reference take unchanged).

**Results (production gates, \gate_girls_final/*_CLARITY.wav\):**

| | playful | gentle |
|---|---|---|
| F0 | 572.5 Hz | 396.9 Hz (calm same girl) |
| shimmer | 10.1 percent (was 14.9) | 12.5 percent (was 15.2) |
| jitter | 0.42 (was n/a) | 0.30 (was 0.40) |
| clipping | 0 percent | 0 percent |
| stretch | 1.0 (none) | 0.85 floor (rarely hit) |

Shimmer now sits BELOW the supplied reference voice\'s own level (22
percent measured on the video core span — a naturally high-variation
young child voice). Raw-vs-final comparisons kept in
\gate_girl_clarity/\ (raw/final pairs per variant). Candidate WAVs for
the listening pass: \gate_girl_clarity/final_D_ts16_cfg20_sp10.wav\,
\gate_girls_final/*_CLARITY.wav\.


## 0. Supplied sample evaluation (the 14 reference files)

The 14 supplied evaluation samples match the 14 files that were in
`voxcpm2-presets/` (10 current + 4 legacy; "(1)" suffixes are OS copy
marks). Objective analysis (`_phase1_analysis.json`):

**Worst offenders (the reported robotic set) — the four LEGACY samples:**

| File | Rate | F0 | Pitch range | Spectral flatness | Problem |
|---|---|---:|---:|---:|---|
| female-warm.wav | 24 kHz | 203 Hz | 6.6 st | 0.0310 (highest) | monotone + heavily processed |
| male-classic.wav | 24 kHz | 112.6 Hz | 7.1 st | 0.0258 | monotone + processed |
| child-bright.wav | 24 kHz | 282 Hz | 25.9 st | 0.0238 | erratic pitch, harsh |
| male-deep.wav | 24 kHz | 96.9 Hz | 35.1 st | 0.0126 | muffled (hf 0.017) + erratic |

All four are 24 kHz outputs of the OLD pipeline (rate bug + double
time-stretch + asetrate/atempo pitch chain) — format inconsistency, high
spectral flatness (buzzy/processed proxy), monotone or erratic pitch.

**Current 10 samples (48 kHz)**: flatness 0.0008–0.0253, pitch ranges
7.8–21.2 st (controlled), no clipping, healthy silence distribution.
Weakest of the set: `male-expressive.wav` (flatness 0.0253, from a large
historical pitch shift) — replaced during this phase by a
style-controlled clone take (flatness 0.0193). `boy-playful.wav` was
replaced by a NATIVE voice-design take (flatness 0.0030, childlike timbre
from the model, not from an adult voice stretched up).

Assessment honesty: no human listening was performed by the agent; the
"robotic/buzzy" judgments above are objective spectral proxies
(spectral flatness, pitch-range stability, format consistency) plus the
documented pipeline defects that produced the four legacy files. Final
quality sign-off requires human listening.

## 1. Root cause of the "slow robotic voice" (verified)

The helper service wrote the model's waveform with a **hardcoded 24 kHz WAV
header while the model actually decodes 48 kHz audio**:

- `AudioVAEV2` in voxcpm 2.0.3 is sample-rate-conditioned; the installed
  model config sets `sample_rate: 16000` (encoder) and
  `out_sample_rate: 48000` (decoder), `VoxCPM2Model.sample_rate = 48000`.
- `sf.write(path, audio, 24000)` put 48 kHz samples under a 24 kHz header →
  every clip played at **exactly half speed and one octave down**.
- The old "pace normalization" then measured the (fictitiously) slow audio
  at the wrong rate and time-stretched it up to 2.2× — double-processing
  speech that was already natural, adding phase-vocoder artifacts.

Evidence from the reported artifact
(`voxcpm2/audio/37a309ae…wav`, 24 kHz header, 13.12 s, 17 words):

| measured (wrong header) | corrected at 48 kHz |
|---|---|
| 78 WPM, median F0 75 Hz | **156 WPM, F0 ~150 Hz** — healthy male narrator |
| "slow, deep, robotic" | normal delivery, artifacts from the added stretch |

The real sample-rate handling, measured empirically after the fix
(unconditioned default voice, same 17-word line):

- before fix: 13.12 s @ "24 kHz" (78 WPM playback, 75 Hz)
- after fix: **5.76 s @ 48 kHz, 177 WPM, F0 218 Hz, no stretch applied**

The pace guard remains as a safety net, now measured at the NATIVE rate
(`raw_duration_ms` is reported alongside `duration_ms`).

## 2. Actual VoxCPM2 controls used (verified against the installed API)

`VoxCPM.generate()` (voxcpm 2.0.3, `voxcpm/core.py`) supports: `text`,
`prompt_wav_path` + `prompt_text` (continuation mode),
`reference_wav_path` (structurally isolated reference, VoxCPM2 only),
`cfg_value`, `inference_timesteps`, `min_len`/`max_len`, `normalize`
(built-in text normalization), `denoise`, `retry_badcase` +
`retry_badcase_max_times` + `retry_badcase_ratio_threshold`.

NATIVE STYLE/VOICE CONTROLS (verified live, used in this rework):

- **Voice Design**: an inline description prefix —
  `"(A young boy, about eight years old, with a bright, playful …
  voice)…"` — makes the model CREATE a voice from the description alone
  (no reference audio). Used for `boy-playful` (take F0 227.8 Hz,
  flatness 0.0030 — cleaner than the old F0-shifted adult take and
  genuinely childlike in timbre). Results vary between runs (official
  model card) — the seed flow draws and MEASURES takes, selecting by F0
  distance, so variance is handled by selection rather than by trust.
- **Style-controlled cloning**: `"(energetic, cheerful tone)"` prefix +
  reference WAV — steers style while the reference preserves timbre.
  Used for `male-expressive` (cloned from the male-natural reference,
  flatness 0.0193 vs 0.0253 of the old take).
- Voice Design/styled takes that land off-target (measured) are rejected
  by the selection step, not shipped blind.

There is NO native speed or seed control. Everything else in the product
is conditioning + supported post-processing:

- **Conditioning mode**: with a transcript the same WAV is sent as
  `prompt_wav_path` + `prompt_text` AND `reference_wav_path` — the model's
  `ref_continuation` prompt-cache mode (prosody/pitch continue the
  reference AND identity is structurally isolated). Without a transcript:
  reference-only.
- **Text normalization**: `normalize=True` (built-in wetext + inflect
  normalizer; verified: "Chapter 2" → "Chapter two", punctuation kept).
- **Speaking speed**: pitch-preserving `librosa.effects.time_stretch`
  toward `natural anchor (2.6 words/s) × speed`, only when the raw delivery
  drifts >12% below target (or >20% above, capped at a 0.8–2.2 stretch).
  Never sample-rate metadata manipulation.
- **Hot-clip guard**: pure gain adjustment when peaks exceed 0.98
  (verified live: peak 1.0/0.068 % clipped → peak 0.98/0.0 %).
- **Reproducibility option**: `seed` (torch.manual_seed) for identical
  regenerate requests; not set for normal generation.

## 3. The 10 built-in presets

Each preset is an independent configuration: its own reference sample
(selected + F0-refined from random model takes), verbatim transcript,
`cfg_value`, `inference_timesteps` and speaking speed
(`config/local_ai.php` → `local_ai.voxcpm2.presets`).

| # | Slug | Voice | F0 target | cfg | timesteps | speed | Reference F0 (Praat) |
|---|---|---|---:|---:|---:|---:|---:|
| 1 | `male-natural` | Male — Natural Conversational | 132 Hz | 2.0 | 10 | 1.00 | 131.9 Hz (voice design, young-adult) |
| 2 | `male-cinematic` | Male — Deep Cinematic Narrator | 102 Hz | 2.4 | 12 | 0.95 | 102.3 Hz (voice design) |
| 3 | `male-expressive` | Male — Friendly Expressive | 152 Hz | 1.7 | 10 | 1.10 | 152.5 Hz (voice design) |
| 4 | `female-natural` | Female — Natural Conversational | 218 Hz | 2.0 | 10 | 0.95 | 218.4 Hz (voice design) |
| 5 | `female-soft` | Female — Soft Storyteller | 244 Hz | 2.2 | 10 | 0.85 | 243.3 Hz (voice design) |
| 6 | `female-bright` | Female — Bright Expressive | 270 Hz | 1.7 | 10 | 1.00 | 269.9 Hz (voice design) |
| 7 | `boy-playful` | Child Boy — Natural Playful | 280 Hz | 1.8 | 10 | 1.05 | 280.1 Hz (voice design, ~6 yo) |
| 8 | `boy-gentle` | Child Boy — Gentle Storytelling | 247 Hz | 2.1 | 10 | 0.90 | 247.2 Hz (voice design, teddy-bear reader) |
| 9 | `girl-playful` | Child Girl — Natural Playful | 312 Hz | 1.8 | 10 | 1.05 | 279.0 Hz (voice design) |
| 10 | `girl-gentle` | Child Girl — Gentle Storytelling | 288 Hz | 2.1 | 10 | 0.90 | 259.7 Hz (voice design) |

Voice identity honesty:

- VoxCPM2 has NO built-in voices and NO permanent in-model speaker
  profiles. A preset = shared reference sample + transcript that conditions
  every synthesis (`ref_continuation` mode). Reference samples live on the
  private media disk (`voxcpm2-presets/{category}/*.wav`); regenerate with
  `php scripts/seed_local_voice_presets.php` (service running).
- The samples are SYNTHETIC: voice-design or measured model takes,
  installed with peak normalization and at most small pitch refinement.
  **No reference sample is time-stretched** (stretched references break
  the model's ref_continuation encoder — see section 0d).
- The child presets are **childlike character voices** — no real child's
  voice was used or cloned. They should be previewed before use; delivery
  child-likeness varies by text.
- Legacy assignments keep working: `male-classic`/`male-deep`/
  `female-warm`/`child-bright` map to the closest current preset
  (`legacy_preset_aliases`).

## 4. Benchmark results (final full re-run, 2026-12-13, 40 real generations)

Identical texts for every preset (A conversational, B narration,
C emotional dialogue, D character dialogue). WPM = words/duration at the
native 48 kHz rate. Full per-clip data: `voxcpm2-benchmarks/results.json`.

| Voice | WPM (min–max) | Avg latency | Peak VRAM | Clip% max | Verified |
|---|---|---:|---:|---:|---|
| Male Natural | 166.2–186.0 (avg 172) | 15.8 s | 6034 MB | 0.001 | Yes (objective) |
| Male Cinematic | 136.7–159.2 (avg 148) | 22.6 s | 6132 MB | 0.000* | Yes (objective) |
| Male Expressive | 177.5–207.8 (avg 186) | 15.9 s | 6062 MB | 0.000 | Yes (objective) |
| Female Natural | 139.8–156.0 (avg 150) | 20.6 s | 6181 MB | 0.000 | Yes (objective) |
| Female Soft | 141.0–156.0 (avg 149) | 16.4 s | 6057 MB | 0.000 | Yes (objective) |
| Female Bright | 172.1–197.0 (avg 186) | 14.7 s | 6002 MB | 0.000 | Yes (objective) |
| Child Boy Playful | 147.7–187.5 (avg 166) | 17.0 s | 6053 MB | 0.000 | Yes (objective) |
| Child Boy Gentle | 129.6–150.0 (avg 141) | 20.5 s | 6175 MB | 0.000 | Yes (objective) |
| Child Girl Playful | 172.2–203.1 (avg 188) | 13.7 s | 5954 MB | 0.000 | Yes (objective) |
| Child Girl Gentle | 145.7–157.1 (avg 150) | 19.7 s | 6143 MB | 0.001 | Yes (objective) |

\* `male-cinematic` test C clipped (peak 1.0) in the first run — the
hot-clip guard was added and the clip regenerated (peak 0.98, 0.0 %,
148 WPM, F0 106.9 Hz).

Preset samples after the final rework (measured):
`male-natural` 120 Hz · `male-cinematic` 94 Hz · `male-expressive`
153.8 Hz (style-controlled) · `female-natural` 195 Hz · `female-soft`
174 Hz · `female-bright` 247 Hz · `boy-playful` 316.7 Hz (voice-design)
· `boy-gentle` 257 Hz · `girl-playful` 309 Hz · `girl-gentle` 292 Hz.

Assessment honesty:

- **Objective (measured)**: WPM bands, F0, duration, silence distribution,
  clipping, peak/RMS, latency, VRAM — all in the results JSON.
- **Subjective (NOT machine-verifiable)**: naturalness, pronunciation
  quality, emotional expression, voice-identity strength. These require
  HUMAN listening; no score is fabricated here. The objective proxies are
  strong (natural pace bands, target pitch, zero clipping, normal silence
  patterns), but treat "Verified" above as "audio generated + objective
  metrics in target bands", pending a human listen-through.

## 5. Inference latency and memory (RTX 4070, 12 GB)

- Per-clip generation (warm model, `generation_ms`): 10.8 s (short child
  dialogue) – 25.9 s (long narration block); averages per preset
  14.0–21.6 s, roughly proportional to output length.
- Peak VRAM per generation (`torch.cuda.max_memory_allocated`): 5.77–6.18
  GB — fits the 12 GB card with headroom; the GPU lock serializes MOSS /
  Wan / VoxCPM2 anyway.
- Cold model load: ~30 s with warm OS file cache (up to the documented
  2–4 min from cold disk); the model stays cached between requests and is
  dropped after `VOXCPM2_IDLE_UNLOAD_SECONDS` (default 30 s, raised while
  batch generating).

## 6. Speaking speed

Studio options (multipliers over the natural anchor): Relaxed 0.90×,
Normal 1.00×, Natural/Fast 1.10×, Fast 1.20× — stored as
`voice_config.speed` on characters, editable in the character voice
picker, forwarded by the adapter (clamped 0.75–1.5) and applied by the
service as a pitch-preserving stretch. The request-level `speed` is part
of the content-addressed artifact fingerprint, so different speeds do not
collide in cache.

Benchmark WPM at speed 1.00×/preset defaults: 128–205 WPM across all
presets — inside/around the target bands (relaxed narration 115–135,
conversational 135–165, expressive 145–175, child dialogue 130–165);
expressive presets intentionally land at the top of their bands.

## 7. Voice cloning verification (Phase 4)

- Reference WAV + transcript path verified end-to-end (provider
  `referenceAudio()` → base64 → service temp file → `ref_continuation`
  prompt cache → temp file deleted in a finally block).
- Ownership + consent unchanged: profiles are user-owned
  (`VoiceProfile.user_id`), cloned voices require the consent checkbox +
  stored `consent_confirmed_at`/`consent_statement`; samples stay on the
  private media disk and are served server-side only.
- Empirical check (diag): a 48 kHz reference with verbatim transcript
  produces output with median F0 206 Hz vs the reference's 218 Hz and
  matched pace — identity/prosody carry through conditioning.
- Style-controlled cloning (native): `(energetic, cheerful tone)` +
  male-natural reference preserved timbre while steering style — used to
  produce the final `male-expressive` reference.
- Capability statement: reference-audio conditioning PER SYNTHESIS — no
  model-level speaker identity is created or stored.

## 7b. Alternative local TTS model comparison (Phase 4 of the brief)

Fair-comparison candidates and findings (verified via model cards /
official repos, 2026-12-13):

| Model | License | Zero-shot cloning | Verdict |
|---|---|---|---|
| **VoxCPM2** (installed, 2B) | **Apache-2.0 (commercial OK)** | yes + voice design + style control | **SELECTED** |
| CosyVoice2-0.5B | Apache-2.0 | yes | license-valid alternative |
| F5-TTS | cc-by-nc-4.0 | yes | DISQUALIFIED (non-commercial) |
| XTTS-v2 | Coqui CPML | yes | DISQUALIFIED (non-commercial) |
| Fish Speech | cc-by-nc-sa-4.0 | yes | DISQUALIFIED (non-commercial) |

Quantitative comparison (from the FunAudioLLM/CosyVoice2 model card's own
published CV3-Eval table — the strongest available independent numbers):

| Model | test-en WER ↓ | test-en Speaker Sim ↑ | test-zh CER ↓ |
|---|---:|---:|---:|
| **VoxCPM (0.5B)** | **1.85** | **72.9** | **0.93** |
| CosyVoice2 (0.5B) | 2.57 | 65.9 | 1.45 |
| F5-TTS (0.3B) | 2.00 | 64.7 | 1.52 |
| Fun-CosyVoice3 (0.5B) | 2.24 | 71.8 | 1.21 |

Windows/runtime feasibility (this machine, no conda installed):

- CosyVoice2's documented install path requires **Conda** + repo
  submodules (Matcha-TTS) + WeTextProcessing/ttsfrd + sox — its install
  docs only cover Ubuntu/CentOS; pip-only Windows installs of the pynini
  dependency chain are a known failure point. **Not runnable here without
  introducing a new environment toolchain.**
- F5-TTS is pip-installable on Windows but is non-commercial, so it can
  never be the product's model.

Selection: **VoxCPM2 retained** — best published English quality among
license-valid candidates, Apache-2.0, 30 languages, native voice design +
style-controlled cloning, lowest VRAM fit for the 12 GB card (~6 GB
measured peak), and already integrated (provider, GPU lock, streaming
service). Honest caveat: no alternative model was RUN locally in this
environment (blocked by the CosyVoice Windows dependency chain); the
comparison rests on the candidates' own published evaluations plus
license and hardware analysis.

## 8. GPU resource release & failure recovery (mandatory requirement)

Three distinct operations — never conflated:

1. **App-side GPU LOCK** (`App\Services\Gpu\GpuResourceManager`, database
   cache lock): every VoxCPM2 synthesis runs inside `$gpu->run('voxcpm2',
   …, 'task label')` and the lock is released in an unconditional
   `finally` — success, provider exception, OOM, validation failure,
   storage failure all free it. The TTL (1800 s) is the bounded lease for
   a worker killed mid-run (crash cleanup is impossible then); releases
   are token-bound so a retried job cannot release another job's lock.
2. **Transient VRAM** (helper service): after EVERY request — success or
   failure — large intermediate references are dropped, the CUDA
   allocator cache is flushed (`torch.cuda.empty_cache()`) and `gc.collect()`
   runs. The request lock (`_load_lock`) is a `with` block, so a failed
   request can never leave the service busy. Reference WAV temp files are
   deleted in a `finally`.
3. **Persistent model**: stays CACHED across requests (an OOM/failed step
   must not force a multi-minute reload); it is dropped by the idle
   watcher after `VOXCPM2_IDLE_UNLOAD_SECONDS` (default 30 s) or by
   `POST /unload`. Verified live: after generation allocated 5248 MB /
   reserved 5346 MB → 30 s idle → allocated **9 MB** / reserved 22 MB
   (CUDA context overhead), total GPU back to desktop baseline.

**Lock state ≠ VRAM state**: `/health` reports them separately —
`vram_allocated_mb`/`vram_reserved_mb` are measured LIVE at every health
call (≈0 when unloaded, ~5.2 GB cached when loaded), `vram_peak_mb` is the
last generation's peak, plus `generations_ok`/`generations_failed` and
`last_result`/`last_failure` (every failed request is recorded once in the
request handler, including validation rejections).

Automated recovery matrix: `tests/Feature/Phase10/GpuLockRecoveryTest.php`
(14 tests) — success/failure/OOM/model-load-failure/audio-validation/
storage failure all release the lock, bounded lease vs wait window,
retry-after-failure, cancellation, foreign-lock release refusal, stale
owner recovery (recorded as `stale_owner_recovered` events, visible in
`php artisan localai:check`), and other local AI jobs running after a
VoxCPM2 failure.

REAL failure-injection (live service, 2026-12-11): two invalid requests →
HTTP 400 recorded as failures (`generations_failed: 2`,
`last_failure` populated), cached model survived, next valid generation →
HTTP 200 (`generations_ok: 1`, `last_result.outcome: ok`).

## 9. Storage organization & legacy cleanup (Phase 13)

Verified storage layout after cleanup:

```
media-private/
  voxcpm2/                     # (empty — old preview artifacts removed)
  voxcpm2-presets/
    adult-male/   male-natural.wav, male-cinematic.wav, male-expressive.wav
    adult-female/ female-natural.wav, female-soft.wav, female-bright.wav
    child-boy/    boy-playful.wav, boy-gentle.wav
    child-girl/   girl-playful.wav, girl-gentle.wav
  voxcpm2-benchmarks/          # 40 benchmark WAVs + results.json (current)
  verify/                      # verification fixture (vox_test.wav)
  uploads/ renders/ elevenlabs/ …  # untouched user/production data
```

Cleanup record (safe workflow followed):

- **Candidates identified**: 9 files (5 old content-addressed preview
  artifacts from the misrated pipeline + 4 legacy 24 kHz preset samples).
- **Database references**: full-table scan — ZERO rows referenced any of
  them (provider_calls.parameters, generation_jobs.payload, characters,
  audios, scenes, videos). `verify/vox_test.wav` is a tooling fixture —
  protected.
- **Quarantine**: 9 files (4.57 MB) moved to `_quarantine_voxcpm2_20261213/`
  with a SHA-256 manifest; Phase10 test suite passed before deletion.
- **Permanently deleted**: the same 9 files after hash + reference
  re-verification (4.57 MB reclaimed). Protected assets re-verified
  before deletion; no DB rows broke.
- **Service-side temp outputs** (`local_ai/outputs/voxcpm2/`): 245
  experiment/generation temps purged; the directory remains as the
  service's scratch space (regenerated on demand).

## 10. Regeneration tooling

- `php scripts/seed_local_voice_presets.php` — regenerates all 10
  reference samples (random takes → F0 selection → refine) into the
  category subdirectories.
- `php scripts/benchmark_voice_presets.php` — reruns the 40-clip benchmark
  and rewrites `voxcpm2-benchmarks/results.json`.
- `php artisan localai:check` — services + GPU lock (owner, task, held
  time) + last GPU result + recovery events.
