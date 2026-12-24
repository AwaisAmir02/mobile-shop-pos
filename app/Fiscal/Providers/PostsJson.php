<?php

namespace App\Fiscal\Providers;

use App\Fiscal\FiscalResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Posting a bill as JSON, and the answers every authority shares: unreachable, its own error, refused credentials. */
trait PostsJson
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    protected function post(string $url, array $payload, array $headers = []): Response|FiscalResult
    {
        try {
            return Http::timeout((int) config('tax_authorities.timeout', 10))->acceptJson()->withHeaders($headers)->asJson()->post($url, $payload);
        } catch (ConnectionException) {
            return FiscalResult::retryLater('Couldn\'t reach '.$this->name().'. It will be sent again shortly.');
        }
    }

    /** The answers that aren't the authority's verdict on the bill itself, or null to read the verdict. */
    protected function failure(Response $response): ?FiscalResult
    {
        $json = is_array($response->json()) ? $response->json() : null;

        if ($response->status() === 401 || $response->status() === 403) {
            return FiscalResult::rejected($this->name().' refused the credentials (HTTP '.$response->status().'). Check them in Settings > Integrations > Tax authorities.', $json, true);
        }

        if ($response->serverError() || $response->status() === 429) {
            return FiscalResult::retryLater($this->name().' had a problem on its side (HTTP '.$response->status().'). It will be sent again shortly.', $json);
        }

        return null;
    }

    abstract protected function name(): string;
}
