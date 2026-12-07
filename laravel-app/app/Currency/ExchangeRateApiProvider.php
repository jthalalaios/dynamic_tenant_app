<?php

namespace App\Currency;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * exchangerate-api.com v6: GET {url}/{key}/latest/{BASE}
 *
 * The API key is part of the URL, so every error raised here is rebuilt without it:
 * transport errors (cURL messages quote the URL) would otherwise leak it into logs.
 */
class ExchangeRateApiProvider implements ExchangeRateProvider
{
    public function __construct(
        private readonly Http $http,
        private readonly string $url,
        private readonly ?string $key,
        private readonly int $timeout = 10,
    ) {}

    public function name(): string
    {
        return 'exchangerate-api';
    }

    public function latest(string $base): RatesSnapshot
    {
        if (blank($this->key)) {
            throw new ExchangeRateFetchFailed('EXCHANGE_RATE_API_KEY is not configured.');
        }

        try {
            $response = $this->http
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout($this->timeout)
                ->get(rtrim($this->url, '/').'/'.rawurlencode((string) $this->key).'/latest/'.rawurlencode($base))
                ->throw();
        } catch (RequestException $e) {
            $type = $e->response->json('error-type') ?? 'http_'.$e->response->status();

            throw new ExchangeRateFetchFailed("Exchange rate provider refused the request ({$this->redact((string) $type)}).");
        } catch (ConnectionException|Throwable $e) {
            throw new ExchangeRateFetchFailed('Exchange rate provider unreachable: '.$this->redact($e->getMessage()));
        }

        $body = $response->json();

        if (! is_array($body) || ($body['result'] ?? null) !== 'success') {
            $type = is_array($body) ? (string) ($body['error-type'] ?? 'unknown') : 'invalid_json';

            throw new ExchangeRateFetchFailed("Exchange rate provider returned an error ({$this->redact($type)}).");
        }

        if (($body['base_code'] ?? null) !== $base || ! is_array($body['conversion_rates'] ?? null)) {
            throw new ExchangeRateFetchFailed('Exchange rate provider returned an unexpected payload.');
        }

        $rates = [];
        foreach ($body['conversion_rates'] as $code => $value) {
            if (! is_string($code) || preg_match('/^[A-Z]{3}$/', $code) !== 1 || ! (is_int($value) || is_float($value))) {
                continue;
            }

            try {
                // json_encode prints the shortest exact representation of the float ("1.0821")
                $rate = BigDecimal::of((string) json_encode($value))->strippedOfTrailingZeros();
            } catch (MathException) {
                continue;
            }

            if ($rate->isPositive()) {
                $rates[$code] = (string) $rate;
            }
        }

        $rates[$base] = '1';

        // A response without the supported currencies is useless and probably broken
        $missing = array_diff(Currency::codes(), array_keys($rates));
        if ($missing !== []) {
            throw new ExchangeRateFetchFailed('Exchange rate provider is missing rates for: '.implode(', ', $missing));
        }

        ksort($rates);

        $asOf = isset($body['time_last_update_unix']) && is_numeric($body['time_last_update_unix'])
            ? CarbonImmutable::createFromTimestampUTC((int) $body['time_last_update_unix'])
            : null;

        return new RatesSnapshot($base, $rates, $asOf, null);
    }

    private function redact(string $message): string
    {
        return blank($this->key) ? $message : str_replace((string) $this->key, '***', $message);
    }
}
