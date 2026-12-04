<?php

namespace App\Http\Controllers;

use App\Exports\DataExport;
use App\Exports\RegisterExport;
use App\Exports\Snapshot;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The exports a signed-in person downloads (REQ-24, DF-033): the lines of the register, and every
 * financial record they may see. What a file holds, and for whom, is said in App\Exports — here,
 * only how it leaves: written straight to the response as it is read, inside one reading of the
 * database, never kept on the server nor in a cache along the way.
 *
 * Asked by POST, like every form: the choice of lines may be long, and no address of an export
 * stays in a history. An administrator downloads what they see as a user, like anybody.
 */
class ExportController
{
    /** About ten thousand identifiers: a person ticks lines by hand, a page at a time. */
    private const MAX_IDS_LENGTH = 400000;

    /**
     * The lines of the register: those of its filters, or those ticked ("ids"), as CSV or JSON.
     */
    public function transactions(Request $request): StreamedResponse
    {
        // Refusals are kept in a bag of their own: the register is a Livewire page, which puts its own errors in the default one.
        $request->validateWithBag('export', [
            'format' => ['required', 'string', 'in:csv,json'],
            'ids' => ['nullable', 'string', 'max:'.self::MAX_IDS_LENGTH],
        ], ['ids.max' => 'Trop d’opérations cochées pour un seul fichier : exportez plutôt les opérations filtrées.']);
        $export = new RegisterExport($request->all());

        return $request->input('format') === 'csv'
            ? $this->download('operations', 'csv', 'text/csv; charset=UTF-8', $export->csv(...))
            : $this->download('operations', 'json', 'application/json', $export->json(...));
    }

    /**
     * Every financial record the reader may see, as JSON.
     */
    public function data(): StreamedResponse
    {
        return $this->download('donnees', 'json', 'application/json', (new DataExport)->json(...));
    }

    /**
     * A file named after what it is and the day, never after anything read in the data.
     */
    private function download(string $what, string $extension, string $type, Closure $write): StreamedResponse
    {
        return response()->streamDownload(fn () => Snapshot::read($write), "simplebudget-{$what}-".now()->toDateString().".{$extension}", [
            'Content-Type' => $type,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
