<?php

namespace App\Imports;

use Carbon\CarbonImmutable;

/**
 * Reads an OFX statement, 1.x (SGML, tags left open) or 2.x (XML), by scanning its tags as plain
 * text. No XML library is involved: a DOCTYPE is never read and no entity, external or not, is
 * ever resolved; only the five predefined entities and the numeric references are decoded.
 */
final class OfxReader
{
    public static function looksLikeOfx(string $content): bool
    {
        return stripos(substr($content, 0, 4096), '<OFX>') !== false;
    }

    public static function read(string $content): Statement
    {
        if (trim($content) === '') {
            throw new UnreadableStatement('Le fichier est vide.');
        }
        $text = self::normalised($content);

        // One currency only (DF-014): a statement in another one is refused rather than read as euros.
        if (preg_match('/<CURDEF>\s*([A-Za-z]{3})/i', $text, $currency) === 1 && strtoupper($currency[1]) !== 'EUR') {
            throw new UnreadableStatement('Ce relevé n’est pas en euros : seul l’euro est pris en charge.');
        }
        self::assertStatementTags($text);
        $statements = preg_match_all('/<(?:CC)?STMTRS>/i', $text);
        if ($statements > 1) {
            throw new UnreadableStatement('Ce fichier contient plusieurs comptes : exportez un compte à la fois.');
        }
        if ($statements === 1 && preg_match('/<(CCSTMTRS|STMTRS)>/i', $text, $opening, PREG_OFFSET_CAPTURE) === 1) {
            $start = $opening[0][1];
            $close = stripos($text, '</'.$opening[1][0].'>', $start);
            if ($close !== false && preg_match_all('/<STMTTRN>/i', substr($text, $start, $close - $start)) !== preg_match_all('/<STMTTRN>/i', $text)) {
                throw new UnreadableStatement('Des opérations se trouvent hors du relevé de compte.');
            }
        }
        $operations = array_slice(preg_split('/<STMTTRN>/i', $text) ?: [], 1);
        if ($operations === [] && $statements === 0) {
            throw new UnreadableStatement('Ce fichier OFX ne contient aucun relevé de compte.');
        }
        if (count($operations) > CsvReader::MAX_LINES) {
            throw new UnreadableStatement(sprintf('Le fichier contient plus de %d opérations : exportez une période plus courte.', CsvReader::MAX_LINES));
        }

        $lines = [];
        foreach ($operations as $index => $operation) {
            // The block ends at its closing tag, or at the end of the list when that tag is missing.
            $block = self::before('/<\/STMTTRN>|<\/BANKTRANLIST>/i', $operation);
            $tags = self::tags($block);
            // <CURRENCY> says the amount itself is in that currency (<ORIGCURRENCY> only recalls where it came from).
            $foreign = preg_match('/<CURRENCY>(?:(?!<\/CURRENCY>).)*?<CURSYM>\s*([A-Za-z]{3})/is', $block, $currency) === 1 && strtoupper($currency[1]) !== 'EUR';
            $bookedOn = self::date($tags['DTPOSTED'] ?? '');
            $amountCents = self::cents($tags['TRNAMT'] ?? '');
            $name = $tags['NAME'] ?? '';
            $memo = $tags['MEMO'] ?? '';
            $errors = [
                ...($bookedOn === null ? [isset($tags['DTPOSTED']) ? 'Date illisible.' : 'Date absente.'] : []),
                ...($amountCents === null ? [isset($tags['TRNAMT']) ? 'Montant illisible.' : 'Montant absent.'] : []),
                ...($foreign ? ['Montant dans une autre devise que l’euro.'] : []),
            ];

            $lines[] = new StatementLine(
                position: $index + 1,
                bookedOn: $bookedOn,
                amountCents: $amountCents,
                label: CsvReader::label(self::label($name, $memo)),
                reference: CsvReader::reference($tags['FITID'] ?? ''),
                raw: $tags,
                error: $errors === [] ? null : implode(' ', $errors),
            );
        }

        // The balance of the statement is given with its day or not at all.
        $ledger = (preg_split('/<LEDGERBAL>/i', $text, 2) ?: [])[1] ?? '';
        $balance = self::tags(self::before('/<\/LEDGERBAL>|<AVAILBAL>/i', $ledger));
        $balanceCents = self::cents($balance['BALAMT'] ?? '');
        $balanceOn = self::date($balance['DTASOF'] ?? '');

        return $balanceCents === null || $balanceOn === null
            ? new Statement($lines)
            : new Statement($lines, $balanceCents, $balanceOn);
    }

    /**
     * A multi-account file must have complete, disjoint statement blocks. Rewrap each block
     * as its own OFX document, without moving any operation or balance between accounts.
     * An incomplete or ambiguous file is refused rather than silently dropping a line.
     *
     * @return list<array{content: string, label: string, count: int}>
     */
    public static function sections(string $content): array
    {
        $text = self::normalised($content);
        self::assertStatementTags($text);
        $opened = preg_match_all('/<(?:CC)?STMTRS>/i', $text);
        if ($opened === false || $opened < 2) {
            return [];
        }
        if ($opened > 20) {
            throw new UnreadableStatement('Le fichier contient plus de 20 relevés de comptes.');
        }
        $closed = preg_match_all('/<\/(?:CC)?STMTRS>/i', $text);
        preg_match_all('/<(\/?)(CCSTMTRS|STMTRS)>/i', $text, $boundaries, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $blocks = [];
        foreach (array_chunk($boundaries, 2) as $pair) {
            if (count($pair) !== 2 || $pair[0][1][0] !== '' || $pair[1][1][0] !== '/' || strcasecmp($pair[0][2][0], $pair[1][2][0]) !== 0) {
                throw new UnreadableStatement('Les relevés de comptes sont imbriqués ou incomplets.');
            }
            [$start, $end] = [$pair[0][0][1], $pair[1][0][1] + strlen($pair[1][0][0])];
            $block = substr($text, $start, $end - $start);
            $blocks[] = [$block, $pair[0][2][0], $block];
        }
        if ($closed !== $opened || count($blocks) !== $opened || $opened > 20) {
            throw new UnreadableStatement('Les relevés de comptes ne sont pas séparables avec certitude (20 comptes au plus).');
        }
        $total = preg_match_all('/<STMTTRN>/i', $text);
        if ($total === false || $total > CsvReader::MAX_LINES) {
            throw new UnreadableStatement(sprintf('Le fichier contient plus de %d opérations : exportez une période plus courte.', CsvReader::MAX_LINES));
        }

        $sections = [];
        $count = 0;
        foreach ($blocks as $block) {
            $single = "<OFX>\n{$block[0]}\n</OFX>";
            $statement = self::read($single);
            $number = count($statement->lines);
            $count += $number;
            // Only account metadata before the transaction list; never take an account ID from a memo.
            $tags = self::tags(self::before('/<BANKTRANLIST>|<STMTTRN>/i', $block[2]));
            $identifier = $tags['ACCTID'] ?? '';
            $masked = mb_strlen($identifier) > 4 ? '•••• '.mb_substr($identifier, -4) : 'identifiant masqué ou absent';
            $type = match (strtoupper($tags['ACCTTYPE'] ?? '')) {
                'CHECKING' => 'Compte courant',
                'SAVINGS' => 'Épargne',
                'MONEYMRKT' => 'Compte monétaire',
                'CREDITLINE' => 'Crédit',
                default => strtoupper($block[1]) === 'CCSTMTRS' ? 'Carte' : 'Compte',
            };
            $sections[] = ['content' => $single, 'label' => $type.' · '.$masked, 'count' => $number];
        }
        if ($count !== $total) {
            throw new UnreadableStatement('Des opérations se trouvent hors des relevés de comptes : import refusé.');
        }

        return $sections;
    }

    private static function assertStatementTags(string $text): void
    {
        preg_match_all('/<\/?(?:[A-Za-z]*STMTRS|STMTTRN)(?=[\s>\/])[^>]*>/i', $text, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/^<\/?(?:(?:CC)?STMTRS|STMTTRN)>$/i', $tag) !== 1) {
                throw new UnreadableStatement('Type ou syntaxe de relevé OFX non pris en charge.');
            }
        }
    }

    private static function normalised(string $content): string
    {
        try {
            $text = CsvReader::utf8($content, mb_check_encoding($content, 'UTF-8') ? 'UTF-8' : 'Windows-1252');
        } catch (UnreadableStatement) {
            $text = '';
        }
        // Comments are dropped; a CDATA section becomes ordinary escaped text, decoded with the rest.
        $text = preg_replace('/<!--.*?-->/s', '', (string) stristr($text, '<OFX>'));
        $text = preg_replace_callback('/<!\[CDATA\[(.*?)\]\]>/s', fn (array $section): string => htmlspecialchars($section[1], ENT_NOQUOTES, 'UTF-8'), (string) $text);
        if ($text === null || $text === '') {
            throw new UnreadableStatement('Ce fichier n’est pas un relevé OFX lisible.');
        }

        return $text;
    }

    /**
     * The text that comes before the first match of the pattern: a block up to its closing tag.
     */
    private static function before(string $pattern, string $text): string
    {
        return (preg_split($pattern, $text, 2) ?: [''])[0];
    }

    /**
     * The simple tags of a block that hold a value ("<NAME>value", closed or not), by upper-case
     * name; the first occurrence of a name wins.
     *
     * @return array<string, string>
     */
    private static function tags(string $block): array
    {
        preg_match_all('/<([A-Za-z][A-Za-z0-9_.]*)>([^<]+)/', $block, $matches, PREG_SET_ORDER);
        $tags = [];
        foreach ($matches as [, $name, $value]) {
            $value = trim(self::decoded($value));
            if ($value !== '') {
                $tags += [strtoupper($name) => $value];
            }
        }

        return $tags;
    }

    /**
     * Decodes &amp; &lt; &gt; &quot; &apos; and the numeric references of characters a text may hold.
     * Any other entity stays as it is written: nothing is ever fetched or expanded.
     */
    private static function decoded(string $value): string
    {
        return (string) preg_replace_callback('/&(amp|lt|gt|quot|apos|#[0-9]{1,7}|#x[0-9a-f]{1,6});/i', function (array $entity): string {
            $name = strtolower($entity[1]);
            if ($name[0] !== '#') {
                return ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'"][$name];
            }
            $code = $name[1] === 'x' ? (int) hexdec(substr($name, 2)) : (int) substr($name, 1);
            $printable = in_array($code, [0x09, 0x0A, 0x0D], true) || ($code >= 0x20 && ($code < 0x7F || $code > 0x9F));
            $character = $printable ? mb_chr($code, 'UTF-8') : false;

            return $character === false ? $entity[0] : $character;
        }, $value);
    }

    /**
     * DTPOSTED, DTASOF: the day is the first eight digits (YYYYMMDD); the time and the zone that
     * may follow are ignored.
     */
    private static function date(string $value): ?CarbonImmutable
    {
        return preg_match('/^[0-9]{8}/', $value, $day) === 1 ? CsvReader::date($day[0], 'Ymd') : null;
    }

    /**
     * TRNAMT, BALAMT: a sign, digits, and at most two decimals after a dot or a comma. With four
     * decimals or more, zeros beyond the second change nothing and are dropped. Exactly three
     * digits after the separator are refused: nothing tells three decimals ("1.500" = 1,50) from
     * a group of thousands ("1.500" = 1 500), and an amount is never read one way on a guess.
     */
    private static function cents(string $value): ?int
    {
        $value = strlen($value) > 40 ? '' : (string) preg_replace('/^(\s*[+-]?[0-9]*[.,][0-9]{2})0{2,}\s*$/', '$1', $value);

        return CsvReader::cents($value, '.', '') ?? CsvReader::cents($value, ',', '');
    }

    /**
     * NAME then MEMO. Many banks cut NAME at 32 characters and give the whole text in MEMO: when
     * one begins with the other, the longer one is the label, once.
     */
    private static function label(string $name, string $memo): string
    {
        [$name, $memo] = [trim($name), trim($memo)];
        [$lowName, $lowMemo] = [mb_strtolower($name), mb_strtolower($memo)];

        return match (true) {
            $name === '' || str_starts_with($lowMemo, $lowName) => $memo,
            $memo === '' || str_starts_with($lowName, $lowMemo) => $name,
            default => $name.' '.$memo,
        };
    }
}
