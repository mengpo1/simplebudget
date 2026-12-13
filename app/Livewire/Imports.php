<?php

namespace App\Livewire;

use App\Enums\RowOutcome;
use App\Imports\UnreadableStatement;
use App\Models\Account;
use App\Models\Import;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Step 1 of an import (AD-015): an account and one or several statement files. Each file becomes
 * a draft, private to its author, that goes on at App\Livewire\ImportPage. Below: the drafts to
 * finish and the history of the imports of the accounts the reader sees.
 */
#[Layout('components.layout')]
#[Title('Importer')]
class Imports extends Component
{
    use WithFileUploads, WithPagination;

    private const MAX_FILES = 10;

    public string $account = '';

    /** @var array<int, mixed> what the browser sent: uploaded files, once validated */
    public $files = [];

    public ?string $notice = null;

    public function mount(): void
    {
        Import::purgeStaleDrafts();
    }

    /**
     * Named "receive": "upload" is a function of Livewire in the browser, which a form calling an
     * action of that name would run instead of this one.
     */
    public function receive(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $started = $refused = [];
        try {
            $this->readUploads($started, $refused);
        } finally {
            // Accepted, refused, or stopped by a validation: no uploaded copy outlives this request.
            $this->forgetUploads();
        }

        if ($refused !== []) {
            $this->addError('files', implode(' ', $refused));
        }
        if (count($started) === 1 && $refused === []) {
            $this->redirectRoute('imports.show', ['id' => $started[0]->id]);

            return;
        }
        if ($started !== []) {
            $this->notice = count($started).' fichiers reçus : traitez-les un par un ci-dessous. Rien n’est encore écrit dans le registre.';
        }
    }

    /**
     * @param  list<Import>  $started
     * @param  list<string>  $refused
     */
    private function readUploads(array &$started, array &$refused): void
    {
        $this->validate([
            'account' => ['required', 'string'],
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:'.intdiv(Import::MAX_BYTES, 1024)],
        ], [
            'files.required' => 'Choisissez au moins un fichier.',
            'files.max' => 'Dix fichiers au plus à la fois.',
            'files.*.max' => 'Un fichier dépasse la taille autorisée (5 Mo).',
        ]);
        $account = Str::isUuid($this->account) ? Account::query()->active()->find($this->account) : null;
        if ($account === null) {
            throw ValidationException::withMessages(['account' => 'Choisissez un compte en service.']);
        }
        Gate::authorize('update', $account);

        foreach ($this->files as $file) {
            if (! $file instanceof TemporaryUploadedFile) {
                continue;
            }
            $name = Str::limit(mb_scrub($file->getClientOriginalName(), 'UTF-8'), 80);
            try {
                $started[] = $import = Import::start($account, $file->getClientOriginalName(), (string) $file->get());
                // A CSV file is read at once with the settings of the last import its author confirmed on this
                // account, unless the file contradicts them: step 2 is then shown, those settings in place.
                $import->readAsBefore();
            } catch (UnreadableStatement|DomainException $refusal) {
                $refused[] = "« {$name} » : {$refusal->getMessage()}";
            }
        }
    }

    /**
     * Erases every uploaded copy and the note Livewire keeps beside it (name, size).
     */
    private function forgetUploads(): void
    {
        // Whatever the browser put there, a list or not.
        foreach (Arr::wrap($this->files) as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $file->delete();
                FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename().'.json', false));
            }
        }
        $this->reset('files');
    }

    public function abandon(string $id): void
    {
        $this->resetErrorBag();
        $import = Import::findOrNotFound($id);
        try {
            $import->abandon();
            $this->notice = 'Import abandonné : son fichier est effacé, le registre n’a pas changé.';
        } catch (DomainException $refusal) {
            $this->addError('drafts', $refusal->getMessage());
        }
    }

    public function render(): View
    {
        return view('livewire.imports', [
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'drafts' => Import::query()->withoutFile()->where('status', 'draft')->with('account')
                ->withCount(['rows as decided_count' => fn ($rows) => $rows->whereNotNull('decision')])->orderBy('created_at')->get(),
            'history' => Import::query()->withoutFile()->where('status', '!=', 'draft')->with(['account', 'user'])
                // One count for each result recorded with the lines, never two of them added together (AD-031).
                ->withCount(collect(RowOutcome::cases())->mapWithKeys(fn (RowOutcome $outcome) => [
                    "rows as {$outcome->value}_count" => fn ($rows) => $rows->where('outcome', $outcome->value),
                ])->all())
                ->orderByDesc('confirmed_at')->orderBy('id')->paginate(20),
        ]);
    }
}
