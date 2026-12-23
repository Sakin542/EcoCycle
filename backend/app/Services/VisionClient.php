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
}
