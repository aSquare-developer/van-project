<?php

namespace App\Services;

use App\Models\InspectionAttempt;

/**
 * Pre-check that runs before the main model. It answers one question: does the photo show the subject at all.
 * Any problem on the way is an error, never an accept.
 */
class PhotoGate
{
    public function __construct(private RoboflowTransport $transport) {}

    /** @return ?array<string, mixed> The gate settings that apply to the attempt, or null when it has no gate. */
    public function settingsFor(InspectionAttempt $attempt): ?array
    {
        foreach ((array) config('inspections.gates', []) as $gate) {
            if (! ($gate['enabled'] ?? false)) {
                continue;
            }
            $applies = (array) ($gate['applies_to'] ?? []);
            if (in_array($attempt->check_key, $applies, true) || in_array($attempt->model_version, $applies, true)) {
                return $gate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $gate
     * @return array{error: string, retryable: bool, detail?: string, http_status?: ?int, response_body?: ?string}|array{accepted: bool, class: string, confidence: float, model: string}
     */
    public function evaluate(?InspectionAttempt $attempt, array $gate, string $bytes): array
    {
        foreach (['model_id', 'accept_class', 'workspace', 'workflow_id', 'input_name', 'output_name'] as $field) {
            if (! is_string($gate[$field] ?? null) || trim($gate[$field]) === '') {
                return ['error' => 'configuration_error', 'retryable' => false, 'detail' => 'gate_not_configured:'.$field];
            }
        }
        if (! is_numeric($gate['min_confidence'] ?? null) || $gate['min_confidence'] <= 0 || $gate['min_confidence'] > 1) {
            return ['error' => 'configuration_error', 'retryable' => false, 'detail' => 'gate_not_configured:min_confidence'];
        }
        $response = $this->transport->call($attempt, 'gate', $gate['model_id'], $gate['workspace'], $gate['workflow_id'], $gate['input_name'], $bytes);
        if (isset($response['error'])) {
            return $response;
        }
        $invalid = ['error' => 'invalid_response', 'retryable' => false, 'detail' => 'gate_unexpected_payload', 'http_status' => 200, 'response_body' => $response['body']];
        $data = $response['data'];
        $output = is_array($data['outputs'] ?? null) && array_is_list($data['outputs']) && count($data['outputs']) === 1
            ? ($data['outputs'][0][$gate['output_name']] ?? null) : null;
        if (! is_array($output) || ($output['prediction_type'] ?? null) !== 'classification'
            || ($output['resolved_model']['model_id'] ?? null) !== $gate['model_id']
            || ! is_string($output['top'] ?? null) || ! $this->score($output['confidence'] ?? null)
            || ! is_array($output['predictions'] ?? null) || ! array_is_list($output['predictions'])
            || $output['predictions'] === [] || count($output['predictions']) > 100) {
            return $invalid;
        }
        $topScore = null;
        foreach ($output['predictions'] as $item) {
            if (! is_array($item) || ! is_string($item['class'] ?? null) || ! $this->score($item['confidence'] ?? null)) {
                return $invalid;
            }
            if ($item['class'] === $output['top']) {
                $topScore = (float) $item['confidence'];
            }
        }
        $confidence = (float) $output['confidence'];
        if ($topScore === null || abs($topScore - $confidence) > 0.0001) {
            return $invalid;
        }

        return [
            'accepted' => $output['top'] === $gate['accept_class'] && $confidence >= (float) $gate['min_confidence'],
            'class' => $output['top'], 'confidence' => $confidence, 'model' => $gate['model_id'],
        ];
    }

    private function score(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1;
    }
}
