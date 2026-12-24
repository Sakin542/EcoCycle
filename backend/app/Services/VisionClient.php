<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to the EcoCycle vision service (ml/service). The service runs inside the
 * Docker network and needs the shared token in X-Vision-Token.
 */
class VisionClient
{
    public function enabled(): bool
    {
        return filled(config('services.vision.url')) && filled(config('services.vision.token'));
    }

    /**
     * @return array{classification?: array, detections?: list<array>, classifier_model?: string, detector_model?: string}
     *
     * @throws RuntimeException|RequestException
     */
    public function analyze(string $bytes, string $filename): array
    {
        if (! $this->enabled()) {
            throw new RuntimeException('The vision service is not configured.');
        }

        return Http::baseUrl(rtrim(config('services.vision.url'), '/'))
            ->withHeaders(['X-Vision-Token' => config('services.vision.token')])
            ->timeout(config('services.vision.timeout', 30))
            ->acceptJson()
            ->attach('image', $bytes, $filename)
            ->post('/analyze')
            ->throw()
            ->json();
    }

    /**
     * STEP 18: grade suggestion from the optional grading model. Without a model, or for a
     * material it was not trained on, the service answers grade null with a reason (not an error).
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException|RequestException
     */
    public function grade(string $bytes, string $filename, string $material): array
    {
        if (! $this->enabled()) {
            throw new RuntimeException('The vision service is not configured.');
        }

        return Http::baseUrl(rtrim(config('services.vision.url'), '/'))
            ->withHeaders(['X-Vision-Token' => config('services.vision.token')])
            ->timeout(config('services.vision.timeout', 30))
            ->acceptJson()
            ->attach('image', $bytes, $filename)
            ->post('/grade', ['material' => $material])
            ->throw()
            ->json();
    }

    /** GET /health: which models are loaded (STEP 18 adds the grader). @return array<string, mixed> */
    public function health(): array
    {
        return Http::baseUrl(rtrim(config('services.vision.url'), '/'))
            ->timeout(5)->acceptJson()->get('/health')->throw()->json();
    }
}
