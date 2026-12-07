<?php

namespace App\Currency;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use JsonSerializable;

/**
 * A supported ISO 4217 currency and its number of minor-unit digits (config/currency.php).
 *
 * Amounts travel through the app as integers in minor units; this class is the single place
 * that knows how many decimals each currency has.
 */
final readonly class Currency implements JsonSerializable
{
    private function __construct(
        public string $code,
        public int $decimals,
    ) {}

    /**
     * @throws UnsupportedCurrency
     */
    public static function of(string $code): self
    {
        $code = strtoupper(trim($code));
        $decimals = self::registry()[$code] ?? null;

        if ($decimals === null) {
            throw new UnsupportedCurrency($code);
        }

        return new self($code, $decimals);
    }

    public static function base(): self
    {
        return self::of((string) config('currency.base'));
    }

    public static function isSupported(?string $code): bool
    {
        return is_string($code) && array_key_exists(strtoupper($code), self::registry());
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::registry());
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return array_map(fn (string $code) => self::of($code), self::codes());
    }

    public function is(self|string $other): bool
    {
        return $this->code === ($other instanceof self ? $other->code : strtoupper($other));
    }

    /**
     * 10^decimals: how many minor units make one major unit.
     */
    public function minorFactor(): BigInteger
    {
        return BigInteger::ten()->power($this->decimals);
    }

    /**
     * 1250 (minor units) => "12.50" for EUR, "1250" for JPY, "1.250" for KWD.
     */
    public function toMajor(int $minor): BigDecimal
    {
        return BigDecimal::ofUnscaledValue($minor, $this->decimals);
    }

    /**
     * "12.5" => 1250 for EUR. Extra precision is rounded half up (commercial rounding).
     */
    public function toMinor(BigDecimal|string|int $major): int
    {
        return BigDecimal::of($major)->toScale($this->decimals, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    /**
     * @return array{code: string, decimals: int}
     */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'decimals' => $this->decimals];
    }

    /**
     * @return array<string, int>
     */
    private static function registry(): array
    {
        return config('currency.supported', []);
    }
}
