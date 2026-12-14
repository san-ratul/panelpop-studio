<?php

namespace App\Http\Controllers;

use App\AI\Exceptions\ProviderException;
use App\AI\ProviderCallContext;
use App\AI\ProviderGateway;
use App\AI\ProviderManager;
use App\AI\Results\AudioResult;
use App\Enums\ProviderCapability;
use App\Enums\ProviderOperation;
use App\Models\Project;
use App\Models\VoiceProfile;
use App\Models\VoiceSample;
use App\Services\AudioDurationProbe;
use App\Services\VoicePreviewService;
use App\Services\Voices\VoiceProfileResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Voice Studio: built-in preset voice library (10 voices, grouped by
 * category), custom voice library (cloned + preset profiles), voice
 * sample upload with consent, previews and ownership-enforced management.
 *
 * Capability honesty: the page shows WHAT the configured TTS provider can
 * do with custom voices (VoxCPM2 = reference-audio zero-shot cloning;
 * ElevenLabs = provider voice ids; OpenAI/Replicate = no custom voices).
 * The child presets are labeled honestly as synthesized childlike
 * character voices (tuned adult reference samples — never real children).
 */
final class VoiceStudioController extends Controller
{
    private const ALLOWED_SAMPLE_MIMES = [
        'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'audio/vnd.wave' => 'wav',
        'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3',
        'audio/flac' => 'flac', 'audio/x-flac' => 'flac',
        'audio/ogg' => 'ogg', 'application/ogg' => 'ogg',
        'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac',
    ];

    /** Speaking-speed presets offered for local voices (multipliers over
     * the model's natural pace anchor; clamped by the adapter 0.75–1.5). */
    public const SPEED_OPTIONS = [
        ['value' => 0.9, 'label' => 'Relaxed (0.9x)'],
        ['value' => 1.0, 'label' => 'Normal (1.0x)'],
        ['value' => 1.1, 'label' => 'Natural/Fast (1.1x)'],
        ['value' => 1.2, 'label' => 'Fast (1.2x)'],
    ];

    public function __construct(
        private readonly AudioDurationProbe $durationProbe,
        private readonly VoiceProfileResolver $profiles,
        private readonly ProviderGateway $gateway,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $profiles = VoiceProfile::query()
            ->where('user_id', $user->id)
            ->with('sample')
            ->orderByDesc('id')
            ->get();

        $providerSlug = null;

        try {
            $providerSlug = app(ProviderManager::class)->configuredProviderSlug(ProviderCapability::Tts);
        } catch (\Throwable) {
            $providerSlug = null;
        }

        return inertia('VoiceStudio/Index', [
            'profiles' => $profiles->map(fn (VoiceProfile $profile): array => $this->presentProfile($profile))->all(),
            'samples' => VoiceSample::query()
                ->where('user_id', $user->id)
                ->orderByDesc('id')
                ->get()
                ->map(fn (VoiceSample $sample): array => [
                    'id' => $sample->id,
                    'name' => $sample->original_filename ?? "Sample #{$sample->id}",
                    'duration_ms' => $sample->duration_ms,
                    'size_bytes' => $sample->size_bytes,
                ])->all(),
            'presets' => app(VoiceProfileResolver::class)->presetLibrary(),
            'speedOptions' => self::SPEED_OPTIONS,
            'ttsProvider' => $providerSlug,
            'capabilities' => $this->capabilitiesFor($providerSlug),
            'maxSampleMb' => $this->maxSampleMb(),
        ]);
    }

    /**
     * Streams a synthesized preview of a built-in preset voice through the
     * standard preview pipeline (fixed sample line → content-addressed
     * artifact reuse → zero extra cost on repeats). The preview uses the
     * preset's own configuration (reference sample + transcript + cfg +
     * speed), never the user's settings.
     */
    public function previewPreset(Request $request, string $slug): StreamedResponse
    {
        $library = app(VoiceProfileResolver::class)->presetLibrary();
        $preset = null;

        foreach ($library as $entry) {
            if ($entry['slug'] === $slug) {
                $preset = $entry;
                break;
            }
        }

        abort_if($preset === null, 404, 'Unknown voice preset.');
        abort_unless($preset['sample_ready'], 409, 'This preset has no generated reference sample yet.');

        $project = Project::query()
            ->where('user_id', $request->user()->id)
            ->find((int) $request->integer('project_id'));

        if ($project === null) {
            $project = Project::query()->where('user_id', $request->user()->id)->first();
        }

        abort_if($project === null, 404, 'Create a project first to synthesize voice previews.');

        try {
            $preview = app(VoicePreviewService::class)->preview($project, $preset['value'], null);
        } catch (ProviderException $exception) {
            abort(502, 'Voice preview failed: '.$exception->getMessage());
        }

        $disk = Storage::disk($preview['disk']);

        abort_unless($disk->exists($preview['path']), 404);

        return response()->streamDownload(function () use ($disk, $preview): void {
            echo $disk->get($preview['path']);
        }, 'preset-preview.wav', [
            'Content-Type' => $preview['mime'],
            'Cache-Control' => 'private, max-age=3600',
            'X-Preview-Reused' => $preview['reused'] ? '1' : '0',
        ]);
    }

    public function storeSample(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'sample' => [
                'required', 'file', 'max:'.($this->maxSampleMb() * 1024),
                'mimetypes:audio/wav,audio/x-wav,audio/wave,audio/vnd.wave,audio/mpeg,audio/mp3,audio/flac,audio/x-flac,audio/ogg,application/ogg,audio/mp4,audio/x-m4a,audio/aac',
            ],
        ]);

        $file = $validated['sample'];
        $extension = self::ALLOWED_SAMPLE_MIMES[$file->getMimeType() ?? ''] ?? $file->getClientOriginalExtension();

        if (! in_array(strtolower($extension), ['wav', 'mp3', 'flac', 'ogg', 'm4a', 'aac'], true)) {
            return back()->with('warning', 'Unsupported voice sample format. Upload WAV, MP3, FLAC, OGG, M4A or AAC.');
        }

        $path = $file->store("voice-samples/{$user->id}", 'media-private');

        $bytes = (string) Storage::disk('media-private')->get($path);
        $duration = $this->durationProbe->measure('media-private', $path);

        $sample = VoiceSample::query()->create([
            'user_id' => $user->id,
            'disk' => 'media-private',
            'path' => $path,
            'original_filename' => mb_substr($file->getClientOriginalName() ?? '', 0, 255),
            'mime' => $file->getMimeType(),
            'size_bytes' => strlen($bytes),
            'duration_ms' => $duration['duration_ms'],
            'status' => 'ready',
        ]);

        return back()->with('success', "Voice sample uploaded ({$sample->id}).");
    }

    public function storeProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        $ttsProvider = $this->currentTtsProvider();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'kind' => ['required', 'in:cloned,preset'],
            'voice_sample_id' => ['nullable', 'integer'],
            'reference_text' => ['nullable', 'string', 'max:5000'],
            'provider_voice_id' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:20'],
            'accent' => ['nullable', 'string', 'max:80'],
            'gender' => ['nullable', 'in:female,male,neutral'],
            'consent' => ['accepted_if:kind,cloned'],
        ]);

        // Cloned voices are ALWAYS local VoxCPM2 (reference-audio zero-shot
        // cloning) so they remain available in the Local tab regardless of
        // the configured default TTS provider. Preset (ElevenLabs) profiles
        // save a provider voice id for the paid tab.
        $profile = VoiceProfile::query()->make([
            'user_id' => $user->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'kind' => $validated['kind'],
            'provider' => $validated['kind'] === 'cloned' ? 'voxcpm2' : ($ttsProvider ?? 'unknown'),
            'language' => $validated['language'] ?? null,
            'accent' => $validated['accent'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'reference_text' => $validated['reference_text'] ?? null,
            'provider_voice_id' => $validated['provider_voice_id'] ?? null,
        ]);

        if ($validated['kind'] === 'cloned') {
            $sampleId = $validated['voice_sample_id'] ?? null;
            $sample = $sampleId !== null
                ? VoiceSample::query()->where('user_id', $user->id)->find($sampleId)
                : null;

            if ($sample === null) {
                return back()->with('warning', 'Upload a voice sample first — cloning needs the reference audio.');
            }

            $profile->voice_sample_id = $sample->id;
            $profile->model = 'openbmb/VoxCPM2';
            $profile->consent_confirmed_at = now();
            $profile->consent_statement = 'I confirm I own this voice or have the voice owner\'s permission to create a synthetic copy of it.';
        }

        $profile->save();

        return back()->with('success', "Voice \"{$profile->name}\" saved to your library.");
    }

    public function update(Request $request, VoiceProfile $voiceProfile): RedirectResponse
    {
        abort_unless($voiceProfile->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $voiceProfile->update($validated);

        return back()->with('success', 'Voice updated.');
    }

    public function destroy(Request $request, VoiceProfile $voiceProfile): RedirectResponse
    {
        abort_unless($voiceProfile->user_id === $request->user()->id, 403);

        $voiceProfile->delete();

        return back()->with('success', 'Voice removed from your library.');
    }

    public function destroySample(Request $request, VoiceSample $voiceSample): RedirectResponse
    {
        abort_unless($voiceSample->user_id === $request->user()->id, 403);

        if ($voiceSample->profiles()->exists()) {
            return back()->with('warning', 'This sample is used by a saved voice. Delete the voice first.');
        }

        Storage::disk($voiceSample->disk)->delete($voiceSample->path);
        $voiceSample->delete();

        return back()->with('success', 'Voice sample deleted.');
    }

    /**
     * Streams a short preview synthesized through the configured TTS
     * provider with the profile's voice data (content-addressed cache via
     * the provider's cachedArtifactPath hook).
     */
    public function preview(Request $request, VoiceProfile $voiceProfile): StreamedResponse
    {
        abort_unless($voiceProfile->user_id === $request->user()->id, 403);

        $project = null;

        if ($request->filled('project_id')) {
            $project = Project::query()->where('user_id', $request->user()->id)->find((int) $request->integer('project_id'));
        }

        if ($project === null) {
            $project = Project::query()->where('user_id', $request->user()->id)->first();

            if ($project === null) {
                abort(404, 'Create a project first to synthesize voice previews.');
            }
        }

        $resolved = app(ProviderManager::class)->resolve(ProviderCapability::Tts, $project);
        $voiceConfig = $this->profiles->resolveForConfig($voiceProfile, $resolved->provider);

        $text = 'Hi there! This is how this voice will sound in your cartoon.';

        $audio = $this->gateway->call(
            $resolved,
            ['kind' => 'preview', 'input_chars' => mb_strlen($text)],
            fn (): AudioResult => $resolved->ttsAdapter()->synthesize($text, $voiceConfig),
            new ProviderCallContext($project->id, null, $request->user()->id, ProviderOperation::VoicePreview),
        );

        $stream = Storage::disk($audio->disk)->readStream($audio->path);

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
        }, 200, [
            'Content-Type' => $audio->mime,
            'Content-Length' => (string) $audio->sizeBytes,
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function presentProfile(VoiceProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'description' => $profile->description,
            'kind' => $profile->kind,
            'provider' => $profile->provider,
            'model' => $profile->model,
            'provider_voice_id' => $profile->provider_voice_id,
            'language' => $profile->language,
            'accent' => $profile->accent,
            'gender' => $profile->gender,
            'has_sample' => $profile->voice_sample_id !== null,
            'sample_duration_ms' => $profile->sample?->duration_ms,
            'consent_confirmed_at' => $profile->consent_confirmed_at?->toIso8601String(),
            'created_at' => $profile->created_at?->toIso8601String(),
            'preview_url' => route('voice-studio.profiles.preview', ['voiceProfile' => $profile->id]),
        ];
    }

    private function currentTtsProvider(): ?string
    {
        try {
            return app(ProviderManager::class)->configuredProviderSlug(ProviderCapability::Tts);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function capabilitiesFor(?string $provider): array
    {
        return match ($provider) {
            'voxcpm2' => [
                'supports_custom_voices' => true,
                'method' => 'reference_audio_cloning',
                'note' => 'Local VoxCPM2 clones voices zero-shot from a reference sample + transcript. There are no permanent in-model voices: your library stores the reference, and each synthesis conditions on it.',
            ],
            'elevenlabs' => [
                'supports_custom_voices' => true,
                'method' => 'provider_voice_id',
                'note' => 'ElevenLabs custom voices are provider-side voice ids. Save an existing ElevenLabs voice id (or one created in the ElevenLabs dashboard) as a profile for reuse.',
            ],
            'openai', 'replicate' => [
                'supports_custom_voices' => false,
                'method' => 'none',
                'note' => 'The configured provider offers built-in voices only — no custom voice support in its documented API.',
            ],
            default => [
                'supports_custom_voices' => false,
                'method' => 'none',
                'note' => 'No TTS provider is configured.',
            ],
        };
    }

    private function maxSampleMb(): int
    {
        return max(1, (int) config('audio.voice_sample_max_mb', 20));
    }
}
