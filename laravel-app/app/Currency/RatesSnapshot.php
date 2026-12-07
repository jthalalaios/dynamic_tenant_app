<?php

namespace App\Currency;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Exchange rates against one base currency: `rates[CODE]` units of CODE buy one unit of `base`.
 * Rates are decimal strings so no float ever touches money.
 */
final readonly class RatesSnapshot
{
    /**
     * @param  array<string, string>  $rates
     */
    public function __construct(
        public string $base,
        public array $rates,
        // When the provider last updated these rates
        public ?CarbonImmutable $asOf,
        // When this app last fetched them successfully
        public ?CarbonImmutable $fetchedAt,
    ) {}

    public static function empty(string $base): self
    {
        return new self($base, [], null, null);
    }

    public function isEmpty(): bool
    {
        return $this->rates === [];
    }

    public function rate(string $code): ?BigDecimal
    {
        if ($code === $this->base) {
            return BigDecimal::one();
        }

        return isset($this->rates[$code]) ? BigDecimal::of($this->rates[$code]) : null;
    }

    public function isStale(int $maxAgeHours): bool
    {
        return $this->fetchedAt === null || $this->fetchedAt->lt(now()->subHours($maxAgeHours));
    }

    /**
     * @return array{base: string, rates: array<string, string>, as_of: ?string, fetched_at: ?string}
     */
    public function toArray(): array
    {
        return [
            'base' => $this->base,
            'rates' => $this->rates,
            'as_of' => $this->asOf?->toIso8601String(),
            'fetched_at' => $this->fetchedAt?->toIso8601String(),
        ];
    }

    /**
     * @param  array{base: string, rates: array<string, string>, as_of: ?string, fetched_at: ?string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['base'],
            $data['rates'],
            isset($data['as_of']) ? CarbonImmutable::parse($data['as_of']) : null,
            isset($data['fetched_at']) ? CarbonImmutable::parse($data['fetched_at']) : null,
        );
    }
}
