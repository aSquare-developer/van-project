<?php

namespace Tests\Feature;

use App\Enums\CheckStatus;
use App\Enums\Role;
use App\Models\InspectionAttempt;
use App\Models\ShiftCheck;
use App\Models\User;
use App\Models\VisionModelRevision;
use App\Services\InspectionAnalysis;
use App\Services\InspectionPhotoSubmission;
use App\Services\PhotoPreprocessor;
use App\Services\ShiftWorkflow;
use App\Services\VisionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\CreatesInspectionPhotos;
use Tests\TestCase;

class PhotoGateTest extends TestCase
{
    use CreatesInspectionPhotos, RefreshDatabase;

    private const GATE_URL = 'https://serverless.roboflow.com/infer/workflows/lisettes-workspace/shelf-gate-test';

    private const MODEL_URL = 'https://serverless.roboflow.com/infer/workflows/lisettes-workspace/silicone-shelf-status-test';

    private const GATE_MODEL = 'lisettes-workspace/shelf_gate-2-convnext_tiny-t1';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('inspection-photos');
        Http::preventStrayRequests();
        config([
            'inspections.roboflow.api_key' => 'server-test-key', 'inspections.roboflow.automatic_decisions' => true,
            'inspections.gates.shelf' => [
                'enabled' => true, 'applies_to' => ['lisettes-workspace/silicone-shelf-status-2-resnet18-t1'],
                'model_id' => self::GATE_MODEL, 'accept_class' => 'shelf', 'min_confidence' => 0.85,
                'workspace' => 'lisettes-workspace', 'workflow_id' => 'shelf-gate-test', 'input_name' => 'image', 'output_name' => 'predictions',
            ],
        ]);
    }

    private function attempt(array $settings = ['automatic_decisions' => true]): InspectionAttempt
    {
        $revision = VisionModelRevision::factory()->create();
        $revision = VisionModelRevision::factory()->create(['settings' => array_replace($revision->settings, $settings)]);
        $definition = app(VisionCatalog::class)->definition('rf_revision_'.$revision->id);
        $check = ShiftCheck::factory()->create(['check_key' => 'rf_revision_'.$revision->id,
            'expected_class' => $definition['passing_class'], 'analysis_config' => $definition]);

        return app(InspectionPhotoSubmission::class)->submit($check->shift->worker, $check, $this->photo(), Str::uuid()->toString());
    }

    private function gateBody(string $top, float $confidence, array $extra = []): array
    {
        $other = $top === 'shelf' ? 'not_shelf' : 'shelf';

        return ['outputs' => [['predictions' => array_replace([
            'resolved_model' => ['model_id' => self::GATE_MODEL], 'image' => ['width' => 1280, 'height' => 960],
            'predictions' => [['class' => $top, 'class_id' => 0, 'confidence' => $confidence], ['class' => $other, 'class_id' => 1, 'confidence' => round(1 - $confidence, 4)]],
            'top' => $top, 'confidence' => $confidence, 'prediction_type' => 'classification',
        ], $extra)]]];
    }

    private function classifierBody(string $top = 'occupied', float $confidence = 0.968): array
    {
        return ['outputs' => [['predictions' => [
            'resolved_model' => ['model_id' => 'lisettes-workspace/silicone-shelf-status-2-resnet18-t1'], 'image' => ['width' => 1280, 'height' => 960],
            'predictions' => [['class' => $top, 'class_id' => 0, 'confidence' => $confidence]],
            'top' => $top, 'confidence' => $confidence, 'prediction_type' => 'classification',
        ]]]];
    }

    private function fake(mixed $gate, mixed $model = null): void
    {
        $this->freshHttp();
        Http::fake([self::GATE_URL => $gate, self::MODEL_URL => $model ?? Http::response($this->classifierBody())]);
    }

    private function freshHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function sentTo(string $url): int
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === $url)->count();
    }

    public function test_not_shelf_gives_invalid_photo_and_the_shelf_classifier_is_never_called(): void
    {
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('not_shelf', 0.99)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $attempt->refresh();
        $this->assertSame('invalid_photo', $attempt->result);
        $this->assertSame(CheckStatus::InvalidPhoto, $attempt->check->status);
        $this->assertSame(['rejected', 'not_shelf', 0.99], [$attempt->gate_outcome, $attempt->gate_class, $attempt->gate_confidence]);
        $this->assertNull($attempt->confidence);
        $this->assertSame(1, $this->sentTo(self::GATE_URL));
        $this->assertSame(0, $this->sentTo(self::MODEL_URL));
    }

    public function test_confident_shelf_goes_on_to_the_shelf_classifier(): void
    {
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('shelf', 0.99)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $attempt->refresh();
        $this->assertSame('passed', $attempt->result);
        $this->assertSame(0.968, $attempt->confidence);
        $this->assertSame(['accepted', 'shelf', 0.99, self::GATE_MODEL], [$attempt->gate_outcome, $attempt->gate_class, $attempt->gate_confidence, $attempt->gate_model]);
        $this->assertSame(1, $this->sentTo(self::MODEL_URL));
    }

    public function test_shelf_below_the_minimum_confidence_is_an_invalid_photo(): void
    {
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('shelf', 0.5)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $this->assertSame('invalid_photo', $attempt->refresh()->result);
        $this->assertSame(0, $this->sentTo(self::MODEL_URL));
    }

    public function test_a_roboflow_error_on_any_step_is_an_analysis_error_never_passed(): void
    {
        $failures = [
            'gate 403' => [Http::response('forbidden', 403), null],
            'gate empty body' => [Http::response('', 200), null],
            'gate wrong model' => [Http::response($this->gateBody('shelf', 0.99, ['resolved_model' => ['model_id' => 'other/model-1']])), null],
            'classifier 403' => [Http::response($this->gateBody('shelf', 0.99)), Http::response('forbidden', 403)],
            'classifier empty body' => [Http::response($this->gateBody('shelf', 0.99)), Http::response('', 200)],
            'classifier malformed' => [Http::response($this->gateBody('shelf', 0.99)), Http::response(['outputs' => []])],
        ];
        foreach ($failures as $name => [$gate, $model]) {
            $attempt = $this->attempt();
            $this->fake($gate, $model);
            app(InspectionAnalysis::class)->run($attempt->id);
            $attempt->refresh();
            $this->assertSame('analysis_error', $attempt->result, $name);
            $this->assertSame('error', $attempt->status, $name);
            $this->assertSame(CheckStatus::AnalysisError, $attempt->check->status, $name);
        }
    }

    public function test_a_gate_server_outage_is_retried_and_never_passes(): void
    {
        $attempt = $this->attempt();
        $this->fake(Http::response('down', 503));
        for ($run = 1; $run <= 3; $run++) {
            app(InspectionAnalysis::class)->run($attempt->id);
            $this->travel(61)->seconds();
        }
        $attempt->refresh();
        $this->assertSame('analysis_error', $attempt->result);
        $this->assertSame(0, $this->sentTo(self::MODEL_URL));
    }

    public function test_an_enabled_gate_without_a_workflow_fails_closed(): void
    {
        config(['inspections.gates.shelf.workflow_id' => null]);
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('shelf', 0.99)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $this->assertSame('analysis_error', $attempt->refresh()->result);
        $this->assertSame(0, $this->sentTo(self::MODEL_URL));
        $this->assertSame(0, $this->sentTo(self::GATE_URL));
    }

    public function test_a_disabled_gate_is_skipped_without_any_fallback(): void
    {
        config(['inspections.gates.shelf.enabled' => false]);
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('not_shelf', 0.99)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $attempt->refresh();
        $this->assertSame('passed', $attempt->result);
        $this->assertNull($attempt->gate_outcome);
        $this->assertSame(0, $this->sentTo(self::GATE_URL));
        // Still no fallback: without a real model answer there is no pass.
        $attempt = $this->attempt();
        $this->fake(Http::response('', 200), Http::response('', 500));
        app(InspectionAnalysis::class)->run($attempt->id);
        $this->assertNotSame('passed', $attempt->refresh()->result);
    }

    public function test_an_empty_paper_roll_detector_answer_is_failed_or_an_error_never_passed(): void
    {
        $detector = fn (): InspectionAttempt => $this->attempt([
            'analysis_type' => 'object_detection', 'model_id' => 'lisettes-workspace/paper-roll-g4s4t-2-rfdetr-small-t1', 'workflow_id' => 'paper-roll-test',
            'passing_class' => 'paper roll', 'failing_class' => null, 'uncertain_classes' => [], 'min_count' => 1, 'automatic_decisions' => true,
        ]);
        $url = 'https://serverless.roboflow.com/infer/workflows/lisettes-workspace/paper-roll-test';
        foreach ([
            Http::response(['outputs' => [['predictions' => ['image' => ['width' => 1280, 'height' => 960], 'predictions' => []]]]]),
            Http::response('', 200), Http::response('{}', 200), Http::response('null', 200), Http::response('nope', 403),
        ] as $response) {
            $attempt = $detector();
            $this->freshHttp();
            Http::fake([$url => $response]);
            app(InspectionAnalysis::class)->run($attempt->id);
            $this->assertContains($attempt->refresh()->result, ['failed', 'analysis_error']);
            $this->assertSame(0, $this->sentTo(self::GATE_URL));
        }
    }

    public function test_the_sent_photo_and_every_raw_response_are_kept_on_the_attempt(): void
    {
        $attempt = $this->attempt();
        $gate = $this->gateBody('shelf', 0.99);
        $this->fake(Http::response($gate));
        app(InspectionAnalysis::class)->run($attempt->id);
        $attempt->refresh();
        $this->assertStringStartsWith("\xFF\xD8", Storage::disk('inspection-photos')->get($attempt->sent_path));
        $calls = $attempt->calls()->orderBy('id')->get();
        $this->assertSame(['gate', 'model'], $calls->pluck('role')->all());
        $this->assertSame([self::GATE_MODEL, 'lisettes-workspace/silicone-shelf-status-2-resnet18-t1'], $calls->pluck('model_id')->all());
        $this->assertSame($gate, json_decode($calls[0]->response_body, true));
        $this->assertStringNotContainsString('server-test-key', $calls->toJson().$calls->pluck('response_body')->join(''));
    }

    public function test_the_attempt_card_shows_the_pre_check_and_the_retake_hint(): void
    {
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('not_shelf', 0.97)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $check = $attempt->check;
        $this->signIn($check->shift->worker)->get('/shifts/'.$check->shift_id.'/checks/'.$check->id)->assertOk()
            ->assertSee('Retake photo')->assertSee('Move closer so the whole item is in the frame')->assertSee('not_shelf')
            ->assertDontSee(self::GATE_MODEL);
        $this->signIn(User::factory()->create(['role' => Role::Admin]))->get('/shifts/'.$check->shift_id.'/checks/'.$check->id)->assertOk();

        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('shelf', 0.99)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $check = $attempt->check;
        $this->signIn($check->shift->worker)->get('/shifts/'.$check->shift_id.'/checks/'.$check->id)->assertOk()
            ->assertSee('Photo pre-check passed')->assertSee('Score from the classification model');
    }

    public function test_an_invalid_photo_never_counts_as_evidence_for_completing_the_inspection(): void
    {
        $attempt = $this->attempt();
        $this->fake(Http::response($this->gateBody('not_shelf', 0.99)));
        app(InspectionAnalysis::class)->run($attempt->id);
        $shift = $attempt->check->shift->refresh();
        $assessment = app(ShiftWorkflow::class)->assessment($shift);
        $this->assertFalse($assessment['can_complete']);
        $this->assertFalse($assessment['can_request_review']);
    }

    public function test_preprocessing_rotates_by_exif_limits_the_long_side_and_outputs_jpeg(): void
    {
        $source = imagecreatetruecolor(2000, 1000);
        ob_start();
        imagejpeg($source, null, 95);
        $jpeg = (string) ob_get_clean();
        $tiff = "II*\x00\x08\x00\x00\x00".pack('v', 1).pack('vvVv', 0x0112, 3, 1, 6)."\x00\x00".pack('V', 0);
        $app1 = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\x00\x00".$tiff;
        $rotated = (new PhotoPreprocessor)->process(substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
        [$width, $height, $type] = getimagesizefromstring($rotated);
        $this->assertSame(IMAGETYPE_JPEG, $type);
        $this->assertSame([640, 1280], [$width, $height]);
        [$width, $height] = getimagesizefromstring((new PhotoPreprocessor)->process($jpeg));
        $this->assertSame([1280, 640], [$width, $height]);
    }

    public function test_the_eval_command_counts_errors_per_threshold(): void
    {
        $folder = sys_get_temp_dir().'/gate-eval-'.Str::uuid();
        mkdir($folder.'/good', 0777, true);
        mkdir($folder.'/bad', 0777, true);
        $photo = $this->photo();
        copy($photo->getRealPath(), $folder.'/good/a.png');
        copy($photo->getRealPath(), $folder.'/bad/b.png');
        $answers = [$this->gateBody('shelf', 0.9), $this->gateBody('shelf', 0.7)];
        Http::fake([self::GATE_URL => fn () => Http::response(array_shift($answers))]);
        $this->artisan('gate:eval', ['folder' => $folder])->assertSuccessful()
            ->expectsOutputToContain('0.70')->expectsOutputToContain('0.75');
        array_map('unlink', glob($folder.'/*/*'));
        array_map('rmdir', [$folder.'/good', $folder.'/bad', $folder]);
    }
}
