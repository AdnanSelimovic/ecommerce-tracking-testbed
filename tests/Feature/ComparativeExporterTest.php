<?php

namespace Tests\Feature;

use App\Models\BrowserTrackingObservation;
use App\Models\ExperimentRun;
use App\Models\Product;
use App\Models\ServerTrackingDispatch;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ComparativeExporterTest extends TestCase
{
    private string $temp;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        $this->temp = sys_get_temp_dir().'/comparative-export-'.bin2hex(random_bytes(10));
        $this->app->useStoragePath($this->temp);
        $this->dir = storage_path('app/research/collections/fixture');
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
            Queue::assertNothingPushed();
            if (isset($this->temp) && is_dir($this->temp)) File::deleteDirectory($this->temp);
        } finally {
            parent::tearDown();
        }
    }

    private function fixture(string $mode = 'pilot', int $positions = 8, string $variant = 'default', string $experiment = ''): void
    {
        (new Process(['node', base_path('tests/Fixtures/comparative.mjs'), $this->dir,
            $mode, (string) $positions, $variant, $experiment]))->mustRun();
        $m = json_decode(file_get_contents($this->dir.'/manifest.json'), true);
        $fixed = $m['fixed_conditions'];
        $product = Product::factory()->create(['slug' => $fixed['product_slug'], 'price_minor' => 12900]);
        foreach (array_slice($m['runs'], 0, $positions) as $slot) {
            $run = ExperimentRun::create([
                'run_id' => $slot['run_id'], 'status' => 'completed',
                'started_at' => '2026-01-01 00:00:00', 'finished_at' => '2026-01-01 00:00:40',
                'browser' => 'chromium', 'browser_version' => $fixed['chromium_version'],
                'tracking_mode' => $slot['tracking_mode'], 'blocking_mode' => $slot['blocking_mode'],
                'privacy_mode' => $slot['privacy_mode'] ?? 'standard', 'consent_mode' => $slot['consent_mode'] ?? 'full',
                'metadata' => $fixed + ($experiment === 'e1' ? ['ubol_activation' => $slot['blocking_mode'] === 'actual'
                        ? $fixed['ubol_runtime_sha256'] : 'absent'] : []) + Arr::only($slot, ['privacy_mode', 'consent_mode', 'javascript_enabled'])
                    + Arr::only($m, ['git_commit','git_dirty','configuration','node_version','collection_role','experiment_family'])
                    + Arr::only($slot, ['condition_label','replication_index','schedule_position','provider'])
                    + ['collection_batch_id' => 'fixture', 'private' => 'SENSITIVE-METADATA'],
            ]);
            $ids = [];
            foreach ($slot['browser']['events'] as $e) {
                $ids[$e['event_id']] = $run->groundTruthEvents()->create([
                    'event_id' => $e['event_id'], 'event_name' => $e['event_name'], 'product_id' => $product->id,
                    'quantity' => 1, 'currency' => 'EUR', 'value_minor' => 12900, 'occurred_at' => '2026-01-01 00:00:00',
                ])->id;
            }
            $obs = json_decode(file_get_contents($this->dir.'/'.$slot['run_id'].'/browser-observations.json'), true);
            $this->postJson(route('research.automation.runs.observations', $run), ['observations' => $obs])
                ->assertCreated()->assertJsonPath('inserted', count($obs));
            foreach ($slot['server']['dispatches'] as $d) {
                $last = Arr::last($d['attempts']);
                $dispatch = ServerTrackingDispatch::create([
                    'experiment_run_id' => $run->id, 'ground_truth_event_id' => $ids[$d['event_id']],
                    'provider' => $d['provider'], 'status' => $d['status'], 'target_id' => 'SENSITIVE-DESTINATION',
                    'queued_at' => $d['queued_at'], 'first_attempted_at' => $d['attempts'][0]['started_at'] ?? null,
                    'attempt_count' => count($d['attempts']), 'last_http_status' => $last['http_status'] ?? null,
                    'response_payload' => $last ? Arr::only($last, ['events_received','message_count']) : null,
                    'request_payload' => $run->consent_mode === 'partial' ? [
                        'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                        'client_id' => 'test', 'timestamp_micros' => 1,
                        'events' => [['name' => $run->groundTruthEvents()->findOrFail($ids[$d['event_id']])->event_name->value,
                            'params' => ['testbed_event_id' => $d['event_id'], 'testbed_run_id' => $run->run_id,
                                'tracking_channel' => 'server']]],
                    ] : null,
                    'request_context' => ['client_user_agent' => 'SENSITIVE-UA', 'client_ip_address' => '::1'],
                    'last_error_message' => 'SENSITIVE-ERROR',
                ]);
                foreach ($d['attempts'] as $a) {
                    $dispatch->attempts()->create(Arr::only($a, ['started_at','finished_at','latency_ms','http_status','outcome']) + [
                        'attempt_number' => $a['number'], 'error_message' => 'SENSITIVE-ATTEMPT',
                        'response_payload' => Arr::only($a, ['events_received','message_count']) + ['messages' => ['SENSITIVE-RAW']],
                    ]);
                }
            }
        }
    }

    private function export(int $expected = 0): array
    {
        $exit = Artisan::call('research:export-comparative', ['batch' => 'fixture']);
        $this->assertSame($expected, $exit, Artisan::output());
        return json_decode(file_get_contents($this->dir.'/export/dataset.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_expanded_consent_export_separates_ineligible_from_failed_tracking(): void
    {
        $this->fixture('pilot', 16, experiment: 'e2');
        $data = $this->export();
        $this->assertSame(64, $data['validation']['event_count']);
        $this->assertSame(20, $data['validation']['expected_dispatches']);
        $this->assertSame(20, $data['validation']['dispatch_count']);
        $this->assertSame(0, $data['validation']['delivery_outcomes']['browser_without_response']);
        $this->assertSame(['provider_advisory', 'provider_advisory'],
            array_map(fn ($warning) => explode(':', $warning)[1], $data['validation']['diagnostic_warnings']));
        $rows = array_column($data['conditions'], null, 'condition_label');
        $this->assertSame('P05', $rows['P07']['privacy_condition_reference']);
        $this->assertSame('P03', $rows['P07']['tracking_mode_reference']);
        $this->assertSame('P15', $rows['P07']['provider_reference']);
        $this->assertSame(4, $rows['P07']['server_ack_count']);
        $this->assertSame(4, $rows['P14']['server_only_count']);
        $this->assertNull($rows['P14']['browser_loss']);
        $this->assertEquals(1, $rows['P14']['combined_coverage']);
        $this->assertEquals(0, $rows['P10']['combined_coverage']);
        foreach (['P04','P08','P11','P12','P15','P16'] as $label) {
            $this->assertSame(4, $rows[$label]['ground_truth_count']);
            $this->assertNull($rows[$label]['combined_coverage']);
            $this->assertNull($rows[$label]['server_acceptance']);
            $this->assertSame(0, $rows[$label]['server_expected_count']);
            $this->assertSame(0, $rows[$label]['browser_missing_count']);
        }
    }

    public function test_consent_violations_in_persisted_evidence_invalidate_the_export(): void
    {
        $this->fixture('pilot', 16, experiment: 'e2');
        $run = ExperimentRun::where('metadata->condition_label', 'P07')->sole();
        $d = ServerTrackingDispatch::where('experiment_run_id', $run->id)->firstOrFail();
        $payload = $d->request_payload;
        $payload['consent']['ad_user_data'] = 'GRANTED';
        $d->update(['request_payload' => $payload]);
        $denied = ExperimentRun::where('metadata->condition_label', 'P15')->sole();
        $denied->browserTrackingObservations()->create([
            'layer' => 'js_invocation', 'resource_kind' => 'script', 'provider' => 'meta',
            'outcome' => 'issued', 'observed_at' => now(),
        ]);
        $data = $this->export(1);
        $runs = array_column($data['runs'], null, 'condition_label');
        $this->assertContains('browser_consent_violation', $runs['P15']['errors']);
        $this->assertContains('server_consent_payload', $runs['P07']['errors']);
        $this->assertFalse($data['validation']['valid']);
    }

    public function test_expanded_blocking_separates_observed_client_errors_failures_and_missing_transports(): void
    {
        $this->fixture('pilot', 12, experiment: 'e1');
        $data = $this->export();
        $this->assertSame(24, $data['validation']['expected_dispatches']);
        $rows = array_column($data['conditions'], null, 'condition_label');
        $this->assertSame('A', $rows['I']['blocking_mode_reference']);
        $this->assertSame('A', $rows['C']['blocking_mode_reference']);
        $this->assertNull($rows['A']['blocking_mode_reference']);
        $this->assertSame(12, $data['validation']['included_sessions']);
        $this->assertSame(1, $rows['I']['extension_suspected_count']);
        $this->assertSame(1, $rows['I']['network_failure_count']);
        $this->assertSame(1, $rows['I']['no_correlated_transport_count']);
        $this->assertSame(0, $rows['I']['controlled_block_count']);
        $this->assertSame(0, $rows['C']['extension_suspected_count']);
        $this->assertSame(4, $rows['C']['controlled_block_count']);
        $this->assertSame(4, $rows['K']['browser_response_count']);
        $this->assertSame(1, $rows['A']['client_block_error_count']);
        $this->assertSame(0, $rows['A']['extension_suspected_count']);
        $this->assertSame(1, $rows['J']['extension_suspected_count']);
        $runs = array_column($data['runs'], null, 'condition_label');
        $this->assertNotContains('unblocked_response_gap', $runs['I']['review']);
    }

    public function test_export_rejects_missing_activation_even_with_intact_artifacts(): void
    {
        $this->fixture('pilot', 12, 'drift', 'e1');
        $data = $this->export(1);
        $rows = array_column($data['runs'], null, 'condition_label');
        $this->assertContains('browser_profile', $rows['I']['errors']);
    }

    public function test_ingested_interleaved_observations_and_reordered_duplicates_reconcile(): void
    {
        $this->fixture();
        $blocked = ExperimentRun::orderBy('id')->skip(2)->firstOrFail();
        $artifact = json_decode(file_get_contents($this->dir.'/'.$blocked->run_id.'/browser-observations.json'), true);
        $this->assertNotSame(array_column($artifact, 'resource_kind'),
            $blocked->browserTrackingObservations()->orderBy('id')->pluck('resource_kind')->all());

        // Impose a second, unrelated permutation while retaining both identical transports.
        $run = ExperimentRun::orderBy('id')->skip(1)->firstOrFail();
        $rows = $run->browserTrackingObservations()->orderByDesc('id')->get();
        $run->browserTrackingObservations()->delete();
        foreach ($rows as $row) $row->replicate()->save();

        $data = $this->export();
        $this->assertSame([], $data['validation']['integrity_errors']);
        $this->assertSame(8, $data['validation']['included_sessions']);
        $this->assertSame(2, $data['events'][5]['transport_count']);
        $this->assertSame(1, $data['events'][5]['duplicate_count']);
    }

    public static function observationChanges(): array
    {
        return [
            'missing' => ['missing', 'artifact_count'],
            'unexpected' => ['extra', 'artifact_count'],
            'same count, different multiplicities' => ['multiplicity', 'artifact_observation'],
            'swapped event associations' => ['swap', 'artifact_identity'],
            'destination' => ['destination', 'artifact_identity'],
            'lifecycle' => [['outcome' => 'finished'], 'artifact_observation'],
            'different successful response' => [['response_status' => 200], 'artifact_observation'],
            'fingerprint' => [['request_fingerprint' => str_repeat('f', 64)], 'artifact_observation'],
            'duration' => [['duration_ms' => 21], 'artifact_observation'],
            'request path' => [['request_path' => '/changed'], 'artifact_observation'],
            'event name' => [['provider_event_name' => 'other'], 'artifact_observation'],
            'timestamp' => [['observed_at' => '2026-01-01 00:00:01'], 'artifact_observation'],
            'policy' => ['policy', 'artifact_observation'],
        ];
    }

    #[DataProvider('observationChanges')]
    public function test_changed_observation_evidence_stays_invalid(string|array $change, string $error): void
    {
        $this->fixture('pilot', 3);
        $index = $change === 'policy' ? 2 : 1;
        $run = ExperimentRun::orderBy('id')->skip($index)->firstOrFail();
        $network = $run->browserTrackingObservations()->where('layer', 'network')->orderBy('id')->get();
        $first = $network[0];
        if ($change === 'swap') {
            $id = $first->ground_truth_event_id;
            $first->update(['ground_truth_event_id' => $network[1]->ground_truth_event_id]);
            $network[1]->update(['ground_truth_event_id' => $id]);
        } else {
            match ($change) {
                'missing' => $network[1]->delete(),
                'extra' => $network[1]->replicate()->save(),
                'multiplicity' => $network[1]->update($first->only($first->getFillable())),
                'destination' => $first->update(['metadata' => ['destination_matches' => false]]),
                'policy' => $first->update(['metadata' => ['policy_decision' => 'continue']]),
                default => $first->update($change),
            };
        }

        $data = $this->export(1);
        $this->assertSame('invalid', $data['validation']['status']);
        $this->assertContains($error, $data['runs'][$index]['errors']);
        $this->assertSame('invalid', $data['runs'][$index]['integrity']);
    }

    public function test_pilot_uuid_union_retry_latency_diagnostics_and_deterministic_safe_files(): void
    {
        $this->fixture();
        $before = DB::table('experiment_runs')->get()->toJson();
        $data = $this->export();
        $this->assertTrue($data['validation']['valid']);
        $this->assertFalse($data['validation']['final_research_evidence']);
        $this->assertCount(8, $data['runs']);
        $this->assertCount(32, $data['events']);
        $this->assertCount(17, $data['attempts']);
        $this->assertSame(16, $data['validation']['dispatch_count']);
        $b = $data['conditions'][1];
        $this->assertSame(0.75, $b['browser_coverage']);
        $this->assertSame(0.5, $b['strict_coverage']);
        $this->assertSame(0.25, $b['browser_loss']);
        $this->assertSame(0.75, $b['server_acceptance']);
        $this->assertEquals(1, $b['combined_coverage']);
        $this->assertSame(1, $b['server_only_count']);
        $this->assertSame(0.25, $b['recovery_rate']);
        $this->assertEquals(1, $b['missing_recovered_rate']);
        $this->assertSame(2, $b['overlap_count']);
        $this->assertSame(1, $b['duplicate_count']);
        $this->assertSame(1, $b['retry_count']);
        $this->assertSame(2, $b['failed_attempt_count']);
        $this->assertSame(1, $b['failed_dispatch_count']);
        $this->assertSame(5, $b['http_ms_n']);
        $this->assertEquals(30, $b['http_ms_mean']);
        $this->assertEquals(30, $b['http_ms_median']);
        $this->assertSame(4, $b['queue_seconds_n']);
        $this->assertSame(27.5, $b['queue_seconds_mean']);
        $this->assertSame('response_received_aborted', $data['events'][4]['browser_transports'][0]['outcome']);
        $this->assertNull($data['attempts'][2]['queue_wait_seconds']);
        $this->assertSame('http_error', $data['attempts'][1]['failure_category']);
        $this->assertSame([], $data['events'][7]['browser_transports']);
        $this->assertTrue($data['events'][7]['server_only']);
        $this->assertNull($data['conditions'][0]['server_acceptance']);
        $this->assertNull($data['conditions'][0]['missing_recovered_rate']);
        $this->assertNull($data['conditions'][0]['session_browser_coverage_sample_sd']);
        $this->assertSame(1, $data['conditions'][5]['sdk_diagnostic_count']);
        $this->assertSame(4, $data['conditions'][5]['provider_message_count']);
        $this->assertSame(1, $data['conditions'][5]['unmatched_count']);
        $this->assertSame(4, $data['conditions'][7]['controlled_block_count']);
        $this->assertEquals(100, $data['conditions'][7]['tracking_mode_combined_coverage_delta_pp']);
        $this->assertEquals(-100, $data['conditions'][2]['blocking_mode_browser_coverage_delta_pp']);
        $this->assertSame('B', $data['conditions'][5]['provider_reference']);
        $files = File::files($this->dir.'/export');
        $this->assertCount(7, $files);
        foreach ($files as $file) {
            $text = file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('SENSITIVE-', $text);
            $this->assertStringNotContainsString('::1', $text);
            $this->assertStringNotContainsString('client_user_agent', $text);
            if ($file->getExtension() === 'csv') {
                $this->assertSame(count($data[$file->getBasename('.csv')]) + 1, substr_count($text, "\n"));
            }
        }
        $this->assertSame($data, $this->export());
        $this->assertSame($before, DB::table('experiment_runs')->get()->toJson());
    }

    public function test_complete_final_uses_sessions_for_variation_and_full_precision(): void
    {
        $this->fixture('final', 80);
        $data = $this->export();
        $this->assertTrue($data['validation']['final_research_evidence']);
        $this->assertSame(80, $data['validation']['included_sessions']);
        $this->assertCount(320, $data['events']);
        $this->assertSame(160, $data['validation']['dispatch_count']);
        foreach ($data['conditions'] as $row) {
            $this->assertTrue($row['complete']);
            $this->assertSame(10, $row['session_combined_coverage_n']);
            $this->assertSame(40, $row['ground_truth_count']);
        }
        $a = $data['conditions'][0];
        $this->assertSame(9, $a['session_combined_coverage_complete']);
        $this->assertSame(0.975, $a['session_combined_coverage_mean']);
        $this->assertSame(0.75, $a['session_combined_coverage_min']);
        $this->assertEqualsWithDelta(sqrt(0.00625), $a['session_combined_coverage_sample_sd'], 1e-14);
        $this->assertStringContainsString(json_encode($a['session_combined_coverage_sample_sd']),
            file_get_contents($this->dir.'/export/conditions.csv'));
    }

    public function test_partial_batch_retains_attempted_position_and_all_empty_conditions(): void
    {
        $this->fixture('final', 2, 'failed');
        $data = $this->export(1);
        $this->assertSame('incomplete', $data['validation']['status']);
        $this->assertFalse($data['validation']['final_research_evidence']);
        $this->assertCount(3, $data['runs']);
        $this->assertNull($data['runs'][2]['run_id']);
        $this->assertNull($data['runs'][2]['invocation_count']);
        $this->assertCount(8, $data['conditions']);
        $this->assertNull($data['conditions'][2]['browser_coverage']);
        $this->assertNull($data['conditions'][1]['tracking_mode_combined_coverage_delta_pp']);
        $this->assertStringContainsString('DIAGNOSTIC ONLY', file_get_contents($this->dir.'/export/summary.md'));
    }

    public function test_meta_http_success_without_receipt_is_measurable_rejection(): void
    {
        $this->fixture('pilot', 8, 'meta_rejected');
        $data = $this->export();
        $this->assertSame(0.75, $data['conditions'][5]['server_acceptance']);
        $this->assertSame(1, $data['conditions'][5]['failed_dispatch_count']);
        $this->assertSame(3, $data['conditions'][5]['overlap_count']);
    }

    public function test_zero_observed_transports_with_intact_instrumentation_is_a_result(): void
    {
        $this->fixture('pilot', 8, 'no_transports');
        $data = $this->export();
        $this->assertEquals(0, $data['conditions'][0]['browser_coverage']);
        $this->assertEquals(1, $data['conditions'][0]['browser_loss']);
        $this->assertSame(4, $data['conditions'][0]['invocation_count']);
        $this->assertNull($data['events'][0]['browser_http_status']);
        $this->assertNull($data['events'][0]['browser_outcome']);
        $this->assertSame(3, $data['conditions'][1]['server_only_count']);
    }

    public function test_unresolved_dispatch_is_not_a_rejection(): void
    {
        $this->fixture('pilot', 2, 'pending');
        $data = $this->export(1);
        $this->assertSame('incomplete', $data['validation']['status']);
        $this->assertSame('pending', $data['events'][5]['server_status']);
        $this->assertNull($data['events'][5]['server_acknowledged']);
        $this->assertSame(0, $data['conditions'][1]['included_sessions']);
    }

    public function test_wrong_destination_never_qualifies_even_with_a_2xx_response(): void
    {
        $this->fixture('pilot', 1, 'wrong_destination');
        $data = $this->export(1);
        $this->assertSame(0.75, $data['conditions'][0]['browser_coverage']);
        $this->assertFalse($data['events'][2]['browser_response']);
        $this->assertContains('transport_identity', $data['runs'][0]['review']);
    }

    public function test_contamination_wrong_mapping_and_revision_or_configuration_drift_are_invalid(): void
    {
        $this->fixture();
        $runs = ExperimentRun::orderBy('id')->get();
        foreach (['condition_label' => 'E', 'git_commit' => str_repeat('b', 40), 'configuration' => 'wrong',
            'collection_role' => 'comparative_final', 'experiment_family' => 'meta_validation'] as $key => $value) {
            $run = $runs->shift();
            $run->update(['metadata' => array_replace($run->metadata, [$key => $value])]);
        }
        BrowserTrackingObservation::where('experiment_run_id', $runs->first()->id)->first()->update(['provider' => 'meta']);
        $data = $this->export(1);
        $this->assertSame('invalid', $data['validation']['status']);
        $this->assertContains('batch_contamination', $data['validation']['integrity_errors']);
        $this->assertContains('run_mapping', $data['runs'][0]['errors']);
        $this->assertContains('frozen_git_commit', $data['runs'][1]['errors']);
        $this->assertContains('frozen_configuration', $data['runs'][2]['errors']);
        $this->assertContains('foreign_browser_provider', $data['runs'][5]['errors']);
        $this->assertCount(24, $data['events']);
    }

    public function test_changed_artifact_and_invalid_manifest_checksum_are_detected(): void
    {
        $this->fixture('pilot', 1);
        $path = $this->dir.'/manifest.json';
        $m = json_decode(file_get_contents($path), true);
        $m['runs'][0]['round'] = 9;
        file_put_contents($path, json_encode($m));
        file_put_contents($this->dir.'/'.$m['runs'][0]['run_id'].'/browser-summary.json', '{}');
        $data = $this->export(1);
        $this->assertContains('manifest_checksum', $data['validation']['integrity_errors']);
        $this->assertContains('artifact_mismatch', $data['runs'][0]['errors']);
        $this->assertContains('schedule_mapping', $data['runs'][0]['errors']);
    }

    public function test_zero_sessions_and_unsafe_or_active_batches(): void
    {
        $this->fixture('pilot', 0);
        $this->assertSame(1, Artisan::call('research:export-comparative', ['batch' => '../fixture']));
        touch($this->dir.'/.collecting');
        $this->assertSame(1, Artisan::call('research:export-comparative', ['batch' => 'fixture']));
        $this->assertDirectoryDoesNotExist($this->dir.'/export');
        unlink($this->dir.'/.collecting');
        $data = $this->export(1);
        $this->assertSame([], $data['runs']);
        $this->assertNull($data['conditions'][0]['combined_coverage']);
        $this->assertStringContainsString('attempt_number', file_get_contents($this->dir.'/export/attempts.csv'));
        file_put_contents($this->dir.'/export/summary.md', 'existing evidence');
        $this->assertSame(1, Artisan::call('research:export-comparative', ['batch' => 'fixture']));
        $this->assertSame('existing evidence', file_get_contents($this->dir.'/export/summary.md'));
    }
}
