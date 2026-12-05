<?php

namespace App\Support;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An amount in Brazilian reais held as integer cents, so balances never suffer
 * floating point rounding. Immutable. Signed: an opening balance can be negative
 * (an overdrawn checking account) and differences between amounts often are.
 */
final class Money implements JsonSerializable, Stringable
{
    /**
     * What people type in an amount field: "12", "12,5", "1.234,56", "-80,00" or a pasted "1234.56".
     */
    private const INPUT_PATTERN = '/^-?(?:(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{1,2})?|\d+\.\d{1,2})$/';

    /** Keeps amounts well inside a signed 64-bit integer column (R$ 10 trillion either way). */
    public const MAX_CENTS = 1_000_000_000_000_000;

    private function __construct(public readonly int $cents) {}

    public static function fromCents(int $cents): self
    {
        if (abs($cents) > self::MAX_CENTS) {
            throw new InvalidArgumentException("Money outside the supported range, got {$cents} cents.");
        }

        return new self($cents);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * Parses an amount typed in Brazilian notation (comma for decimals, optional dots
     * for thousands, optional "R$" and leading minus). A lone dot followed by one or
     * two digits is read as the decimal separator, since that is what a pasted "19.90" means.
     */
    public static function parse(string $input): self
    {
        return self::tryParse($input)
            ?? throw new InvalidArgumentException("Invalid amount [{$input}].");
    }

    public static function tryParse(string $input): ?self
    {
        $input = preg_replace('/\s+/u', '', str_ireplace('R$', '', $input)) ?? '';

        if (preg_match(self::INPUT_PATTERN, $input) !== 1) {
            return null;
        }

        $negative = str_starts_with($input, '-');
        $input = ltrim($input, '-');

        if (str_contains($input, ',')) {
            [$integer, $fraction] = explode(',', str_replace('.', '', $input));
        } elseif (preg_match('/^\d+\.\d{1,2}$/', $input) === 1) {
            [$integer, $fraction] = explode('.', $input);
        } else {
            [$integer, $fraction] = [str_replace('.', '', $input), ''];
        }

        $integer = ltrim($integer, '0');

        if (strlen($integer) > 16) {
            return null;
        }

        $cents = (int) $integer * 100 + (int) str_pad($fraction, 2, '0');

        if ($cents > self::MAX_CENTS) {
            return null;
        }

        return new self($negative ? -$cents : $cents);
    }

    public function add(self $other): self
    {
        return self::fromCents($this->cents + $other->cents);
    }

    public function subtract(self $other): self
    {
        return self::fromCents($this->cents - $other->cents);
    }

    public function negate(): self
    {
        return new self(-$this->cents);
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }

    public function isZero(): bool
    {
        return $this->cents === 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    /** "R$ 1.234,56" or "-R$ 1.234,56" */
    public function format(): string
    {
        return ($this->isNegative() ? '-' : '').'R$ '.self::digits(abs($this->cents));
    }

    /** "1.234,56" or "-1.234,56": what an edit form shows back to the user. */
    public function toInput(): string
    {
        return ($this->isNegative() ? '-' : '').self::digits(abs($this->cents));
    }

    public function __toString(): string
    {
        return $this->format();
    }

    /**
     * @return array{cents: int, formatted: string}
     */
    public function jsonSerialize(): array
    {
        return ['cents' => $this->cents, 'formatted' => $this->format()];
    }

    /** Integer arithmetic only: number_format() on a float would round large amounts. */
    private static function digits(int $cents): string
    {
        $reais = intdiv($cents, 100);

        return number_format($reais, 0, '', '.').','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
