<?php

namespace App\Services;

use App\Models\InspectionAttempt;
use App\Models\InspectionAttemptCall;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only place that talks to the Roboflow Workflows API. Every call made for an attempt is recorded (status and raw body) on the
 * attempt so a result can be reproduced in Roboflow Test. The API key is never stored or logged.
 */
class RoboflowTransport
{
    private const MAX_BODY = 65536;

    /**
     * @return array{data: array<string, mixed>, body: string}|array{error: string, retryable: bool, detail: string, http_status: ?int, response_body: ?string}
     */
    public function call(?InspectionAttempt $attempt, string $role, string $modelId, string $workspace, string $workflow, string $inputName, string $bytes, ?string $route = null): array
    {
        $key = config('inspections.roboflow.api_key');
        if (! is_string($key) || trim($key) === '') {
            return $this->failure($attempt, $role, $modelId, 'configuration_error', false, 'api_key_missing', null, null);
        }
        $route ??= (string) config('inspections.roboflow.workflow_route', 'infer');
        $workspace = rawurlencode($workspace);
        $workflow = rawurlencode($workflow);
        $path = $route === 'infer' ? '/infer/workflows/'.$workspace.'/'.$workflow : '/'.$workspace.'/workflows/'.$workflow;
        $responseBody = null;
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(30)
                ->withoutRedirecting()->withOptions(['stream' => true])
                ->withHeaders(['Idempotency-Key' => ($attempt?->submission_key ?? Str::uuid()->toString()).'-'.$role])
                ->post('https://serverless.roboflow.com'.$path, [
                    'api_key' => $key,
                    'inputs' => [$inputName => ['type' => 'base64', 'value' => base64_encode($bytes)]],
                ]);
            $responseBody = $response->toPsrResponse()->getBody();
            $body = '';
            while (! $responseBody->eof() && strlen($body) <= self::MAX_BODY) {
                $chunk = $responseBody->read(self::MAX_BODY + 1 - strlen($body));
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            $body = str_replace($key, '[redacted]', $body);
            $status = $response->status();
            if ($status !== 200) {
                return $this->failure($attempt, $role, $modelId, 'service_unavailable', $status === 429 || $response->serverError(), 'http_'.$status, $status, $body);
            }
            $data = strlen($body) <= self::MAX_BODY ? json_decode($body, true) : null;
            if (! is_array($data)) {
                return $this->failure($attempt, $role, $modelId, 'invalid_response', false, strlen($body) > self::MAX_BODY ? 'body_too_large' : 'body_not_json', $status, substr($body, 0, self::MAX_BODY));
            }
            $this->record($attempt, $role, $modelId, 200, 'ok', $body);

            return ['data' => $data, 'body' => $body];
        } catch (Throwable $exception) {
            // Exception text can contain the API key and photo data; only the class is kept.
            return $this->failure($attempt, $role, $modelId, 'service_unavailable', true, 'exception_'.class_basename($exception), null, null);
        } finally {
            $responseBody?->close();
        }
    }

    /** @return array{error: string, retryable: bool, detail: string, http_status: ?int, response_body: ?string} */
    private function failure(?InspectionAttempt $attempt, string $role, string $modelId, string $error, bool $retryable, string $detail, ?int $status, ?string $body): array
    {
        $this->record($attempt, $role, $modelId, $status, $detail, $body);

        return ['error' => $error, 'retryable' => $retryable, 'detail' => $detail, 'http_status' => $status, 'response_body' => $body];
    }

    private function record(?InspectionAttempt $attempt, string $role, string $modelId, ?int $status, string $outcome, ?string $body): void
    {
        if ($attempt === null) {
            return;
        }
        $call = new InspectionAttemptCall;
        $call->forceFill([
            'inspection_attempt_id' => $attempt->id, 'role' => $role, 'model_id' => $modelId,
            'http_status' => $status, 'outcome' => $outcome, 'response_body' => $body,
        ])->save();
    }
}
