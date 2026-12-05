<?php

namespace App\Import;

use App\Support\Money;

/**
 * Reads the transactions of an OFX statement, both the SGML flavour most Brazilian
 * banks still export (OFX 1.x, leaf tags never closed) and the XML one (OFX 2.x).
 * Only <STMTTRN> blocks matter here; balances and headers are ignored.
 */
class OfxParser
{
    public static function looksLikeOfx(string $content): bool
    {
        return preg_match('/OFXHEADER|<OFX>/i', substr($content, 0, 4096)) === 1;
    }

    /**
     * @return list<StatementLine>
     */
    public function parse(string $content): array
    {
        $content = Text::toUtf8($content);

        if (preg_match('/<OFX>/i', $content) !== 1) {
            throw StatementParseError::notOfx();
        }

        // Splitting on the opening tag also copes with files that never close <STMTTRN>.
        $blocks = array_slice(preg_split('/<STMTTRN>/i', $content) ?: [], 1);

        if ($blocks === []) {
            throw StatementParseError::empty();
        }

        $lines = [];

        foreach ($blocks as $index => $block) {
            $block = (preg_split('/<\/STMTTRN>|<\/BANKTRANLIST>/i', $block) ?: [''])[0];
            $number = $index + 1;

            $date = Text::date((string) $this->field($block, 'DTPOSTED'));
            $amount = self::amount((string) $this->field($block, 'TRNAMT'));

            if ($date === null) {
                throw StatementParseError::invalidLine($number, 'a data (DTPOSTED) está ausente ou é inválida');
            }

            if ($amount === null) {
                throw StatementParseError::invalidLine($number, 'o valor (TRNAMT) está ausente ou é inválido');
            }

            $lines[] = new StatementLine(
                $date,
                $amount,
                Text::description($this->field($block, 'MEMO') ?: $this->field($block, 'NAME')),
                $this->field($block, 'FITID') ?: null,
            );
        }

        return $lines;
    }

    /**
     * OFX amounts use a point or a comma as the decimal mark and never group thousands.
     * More than two decimals are rounded half up to the cent.
     */
    public static function amount(string $value): ?Money
    {
        $value = str_replace(',', '.', trim($value));

        if (preg_match('/^([+-]?)(\d{1,16})(?:\.(\d+))?$/', $value, $m) !== 1) {
            return null;
        }

        $fraction = str_pad($m[3] ?? '', 3, '0');
        $cents = (int) $m[2] * 100 + (int) substr($fraction, 0, 2) + ((int) $fraction[2] >= 5 ? 1 : 0);

        return Money::fromCents($m[1] === '-' ? -$cents : $cents);
    }

    private function field(string $block, string $tag): ?string
    {
        if (preg_match('/<'.$tag.'>\s*([^<\r\n]*)/i', $block, $m) !== 1) {
            return null;
        }

        return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }
}
