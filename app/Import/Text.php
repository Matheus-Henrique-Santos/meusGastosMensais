<?php

namespace App\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Small helpers shared by the parsers: bank files arrive in Windows-1252 as often as
 * in UTF-8, and dates come in a handful of shapes.
 */
final class Text
{
    /** Words of statements and card names that say nothing about which card it is. */
    private const COMMON_WORDS = [
        'aut', 'automatico', 'banco', 'brasil', 'card', 'cartao', 'cartoes', 'conta', 'credito', 'da', 'de', 'deb', 'debito',
        'do', 'em', 'fatura', 'faturas', 'final', 'int', 'mercado', 'meu', 'pag', 'pagamento', 'pago', 'pagto', 'pgto', 'ref',
    ];

    public static function toUtf8(string $content): string
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    /**
     * "31/12/2026", "31/12/26", "31-12-2026", "2026-12-31" or OFX's "20261231[hhmmss...]".
     */
    public static function date(string $value): ?CarbonImmutable
    {
        $value = trim($value);

        $parts = null;

        if (preg_match('/^(\d{2})[\/\-.](\d{2})[\/\-.](\d{4})$/', $value, $m) === 1) {
            $parts = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } elseif (preg_match('/^(\d{2})\/(\d{2})\/(\d{2})$/', $value, $m) === 1) {
            $parts = [2000 + (int) $m[3], (int) $m[2], (int) $m[1]];
        } elseif (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(?:[T ]|\d|\[|$)/', $value, $m) === 1) {
            $parts = [(int) $m[1], (int) $m[2], (int) $m[3]];
        }

        if ($parts === null || ! checkdate($parts[1], $parts[2], $parts[0])) {
            return null;
        }

        return CarbonImmutable::create($parts[0], $parts[1], $parts[2]);
    }

    /**
     * What the description is compared by: case, accents and spacing do not matter.
     */
    public static function normalize(string $description): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($description))));
    }

    /**
     * Whether a credit on a card statement is the person paying the invoice ("PAGAMENTO
     * RECEBIDO", "Pgto debito conta") rather than a purchase given back ("PAG*" is a shop
     * that charges through a payment processor).
     */
    public static function isInvoicePayment(string $description): bool
    {
        $text = self::normalize($description);

        return preg_match('/\b(pagamentos?|pagto|pgto|pag(?!\s*\*)|deb(ito)? (automatico|aut)|fatura (paga|quitada))\b/', $text) === 1
            && preg_match('/\b(estorno|est|cancelamento|devolucao|reembolso)\b/', $text) !== 1;
    }

    /**
     * Whether money leaving a bank account reads like a card invoice being paid. Only a hint
     * (a phone bill is a "fatura" too): see CardPayments for what confirms it.
     */
    public static function mentionsCardPayment(string $description): bool
    {
        $text = self::normalize($description);

        return preg_match('/\b(faturas?|cartao|cartoes|card|deb(ito)? (automatico|aut))\b/', $text) === 1
            && preg_match('/\b(compra|anuidade|tarifa|saque|seguros?|consorcio|estorno|cancelamento|devolucao|reembolso)\b/', $text) !== 1
            // "Cartão débito" is a purchase, unless it goes on as "débito automático/em conta".
            && preg_match('/\b(cartao|card) (de )?deb(ito)?\b(?! (aut|automatico|em conta))/', $text) !== 1;
    }

    /** Stronger than a "fatura" or a direct debit, which any company may charge. */
    public static function mentionsCard(string $description): bool
    {
        return preg_match('/\b(cartao|cartoes|card)\b/', self::normalize($description)) === 1;
    }

    /**
     * The words that tell one card from another: "Cartão de Crédito Nubank" is "nubank".
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', self::normalize($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(
            array_unique($words),
            fn (string $word): bool => strlen($word) > 1 && ! in_array($word, self::COMMON_WORDS, true),
        ));
    }

    public static function description(?string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? 'Sem descrição' : mb_substr($value, 0, 140);
    }
}
