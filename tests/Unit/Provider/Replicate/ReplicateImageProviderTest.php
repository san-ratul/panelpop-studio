<?php

namespace Tests\Unit\Provider\Replicate;

use App\AI\Exceptions\ProviderConfigurationException;
use App\AI\Exceptions\ProviderRequestException;
use App\AI\Inputs\CharacterBrief;
use App\AI\Inputs\SceneBrief;
use App\AI\ProviderManager;
use App\Enums\ProviderCapability;
use App\Models\Project;
use Database\Factories\ProviderSettingsFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsRenderFixtures;
use Tests\TestCase;

/**
 * HTTP-fake tests for the Replicate budget image adapter (no real API calls
 * — Http::preventStrayRequests() is armed in the base test case). Shapes
 * mirror the prediction API: POST {base}/predictions {version, input} →
 * {id, status, output} (sync `Prefer: wait`, polled on a hard ceiling), then
 * a token-less CDN download of the image URL.
 */
class ReplicateImageProviderTest extends TestCase
{
    use BuildsRenderFixtures;
    use RefreshDatabase;

    private ProviderManager $manager;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = app(ProviderManager::class);
        $this->project = Project::factory()->create();

        Storage::fake('media-private');

        config(['ai.replicate.image.version' => 'ver_test_9f2a']);
    }

    private function resolveReplicate(?string $model = 'black-forest-labs/flux-schnell'): object
    {
        ProviderSettingsFactory::new()
            ->forCapability(ProviderCapability::Image)
            ->asDefault()
            ->withCredentials('r8-test-credential-1234')
            ->create([
                'provider' => 'replicate',
                'config' => $model === null ? [] : ['model' => $model],
            ]);

        return $this->manager->resolve(ProviderCapability::Image, $this->project);
    }

    private function fakeSuccessfulPrediction(string $imageUrl = 'https://replicate.delivery/test/image.png'): void
    {
        Http::fake([
            'https://api.replicate.com/v1/predictions' => Http::response([
                'id' => 'pred_img_1',
                'status' => 'succeeded',
                'output' => $imageUrl,
            ], 201),
            $imageUrl => Http::response($this->fixturePng(), 200, ['Content-Type' => 'image/png']),
        ]);
    }

    public function test_an_unpinned_version_is_refused(): void
    {
        config(['ai.replicate.image.version' => '']);

        $resolved = $this->resolveReplicate();

        $this->expectException(ProviderConfigurationException::class);
        $this->expectExceptionMessage('not pinned in the catalog');

        $resolved->imageAdapter()->generateCharacterReference(
            new CharacterBrief('Robby', 'A small round robot.'),
            'simple 2D cartoon',
        );
    }

    public function test_character_reference_pins_the_version_and_persists_the_image(): void
    {
        $this->fakeSuccessfulPrediction();

        $resolved = $this->resolveReplicate();

        $result = $resolved->imageAdapter()->generateCharacterReference(
            new CharacterBrief('Robby', 'A small round robot with blue eyes.'),
            'simple 2D cartoon',
        );

        $this->assertSame('media-private', $result->disk);
        $this->assertStringStartsWith('replicate/image/character_reference/', $result->path);
        $this->assertStringEndsWith('.png', $result->path);
        $this->assertSame('image/png', $result->mime);
        $this->assertGreaterThan(0, $result->sizeBytes);

        Storage::disk('media-private')->assertExists($result->path);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://api.replicate.com/v1/predictions') {
                return false;
            }

            $this->assertSame('Bearer r8-test-credential-1234', $request->header('Authorization')[0]);
            $this->assertSame('ver_test_9f2a', $request->data()['version']);

            $input = $request->data()['input'];

            $this->assertStringContainsString('Character reference sheet for "Robby"', $input['prompt']);
            $this->assertStringContainsString('A small round robot with blue eyes', $input['prompt']);
            $this->assertStringContainsString('simple 2D cartoon', $input['prompt']);
            $this->assertSame('1:1', $input['aspect_ratio'], 'square character reference framing');
            $this->assertSame('png', $input['output_format']);

            return true;
        });
    }

    public function test_scene_image_uses_scene_framing_and_prompt_anchored_consistency(): void
    {
        $this->fakeSuccessfulPrediction();

        $resolved = $this->resolveReplicate();

        $result = $resolved->imageAdapter()->generateSceneImage(
            new SceneBrief(
                number: 1,
                imagePrompt: 'Robby paints a fence at dawn.',
                backgroundDescription: 'A small yard with a red barn.',
                style: 'simple_2d_cartoon',
            ),
            [
                new CharacterBrief(
                    'Robby',
                    'A small round robot.',
                    consistencyNotes: 'Round blue body, single antenna, yellow eyes.',
                    referenceDisk: 'media-private',
                    referencePath: 'refs/robby.png',
                ),
            ],
        );

        $this->assertStringStartsWith('replicate/image/scene_image/', $result->path);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://api.replicate.com/v1/predictions') {
                return false;
            }

            $input = $request->data()['input'];

            $this->assertSame('9:16', $input['aspect_ratio'], 'vertical scene framing');
            // Prompt-anchored consistency: NO reference images are sent, and
            // the prompt points at the character style anchors instead of
            // pretending reference images were attached.
            $this->assertStringContainsString('Round blue body, single antenna, yellow eyes', $input['prompt']);
            $this->assertStringContainsString('character style anchors', $input['prompt']);
            $this->assertStringNotContainsString('provided reference image(s)', $input['prompt']);

            return true;
        });
    }

    public function test_a_processing_prediction_is_polled_to_completion(): void
    {
        config(['ai.replicate.image.poll_interval_seconds' => 1]);

        $imageUrl = 'https://replicate.delivery/test/poll.png';

        Http::fake([
            'https://api.replicate.com/v1/predictions' => Http::response([
                'id' => 'pred_img_2',
                'status' => 'processing',
            ], 201),
            'https://api.replicate.com/v1/predictions/pred_img_2' => Http::response([
                'id' => 'pred_img_2',
                'status' => 'succeeded',
                'output' => $imageUrl,
            ]),
            $imageUrl => Http::response($this->fixturePng(), 200, ['Content-Type' => 'image/png']),
        ]);

        $resolved = $this->resolveReplicate();

        $result = $resolved->imageAdapter()->generateSceneImage(
            new SceneBrief(2, 'Robby waters the flowers.'),
            [],
        );

        $this->assertSame('media-private', $result->disk);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.replicate.com/v1/predictions/pred_img_2');
    }

    public function test_a_failed_prediction_surfaces_the_model_error(): void
    {
        Http::fake([
            'https://api.replicate.com/v1/predictions' => Http::response([
                'id' => 'pred_img_3',
                'status' => 'failed',
                'error' => 'The model rejected the request (safety filter).',
            ], 201),
        ]);

        $resolved = $this->resolveReplicate();

        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionMessage('safety filter');

        $resolved->imageAdapter()->generateSceneImage(
            new SceneBrief(3, 'Robby juggling torches.'),
            [],
        );
    }

    public function test_a_non_image_download_is_rejected(): void
    {
        Http::fake([
            'https://api.replicate.com/v1/predictions' => Http::response([
                'id' => 'pred_img_4',
                'status' => 'succeeded',
                'output' => 'https://replicate.delivery/test/not-an-image.png',
            ], 201),
            'https://replicate.delivery/test/not-an-image.png' => Http::response('<html>not an image</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $resolved = $this->resolveReplicate();

        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionMessage('not a decodable image');

        $resolved->imageAdapter()->generateSceneImage(
            new SceneBrief(4, 'Robby reading a book.'),
            [],
        );
    }
}
