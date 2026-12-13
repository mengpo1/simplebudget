<?php

namespace Tests\Feature\Imports;

use Livewire\Features\SupportTesting\Testable;

/**
 * What a page of the imports says, as one line of text: the counts of an import are written in tiles,
 * each count under its name, and read here as a person reads them, any space as a plain one.
 */
trait ReadsImportPages
{
    private static function pageText(Testable $shown): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', html_entity_decode(strip_tags($shown->html()), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
