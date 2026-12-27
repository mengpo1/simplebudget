<?php

namespace App\Livewire;

use App\Enums\RowOutcome;
use App\Imports\OfxReader;
use App\Imports\UnreadableStatement;
use App\Models\Account;
use App\Models\Import;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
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

    /** @var list<array{label: string, count: int}> */
    #[Locked]
    public array $sections = [];

    #[Locked]
    public ?string $mappingHash = null;

    /** @var array<int, mixed> Explicit destination or ignore, one for each section. */
    public array $destinations = [];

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
        if ($this->mappingHash !== null) {
            return;
        }
        $started = $refused = [];
        try {
            $this->validateFiles();
            if (count($this->files) === 1 && $this->files[0] instanceof TemporaryUploadedFile) {
                $content = (string) $this->files[0]->get();
                if (OfxReader::looksLikeOfx($content)) {
                    try {
                        $sections = OfxReader::sections($content);
                    } catch (UnreadableStatement $refusal) {
                        $name = Str::limit(mb_scrub($this->files[0]->getClientOriginalName(), 'UTF-8'), 80);
                        $this->addError('files', "« {$name} » : {$refusal->getMessage()}");

                        return;
                    }
                    if ($sections !== []) {
                        $this->sections = array_map(fn (array $section) => ['label' => $section['label'], 'count' => $section['count']], $sections);
                        $this->mappingHash = hash('sha256', $content);
                        $this->destinations = array_fill(0, count($sections), '');

                        return;
                    }
                }
            }
            $this->readUploads($started, $refused);
        } finally {
            // A multi-account file is held only until the explicit mapping or cancellation.
            if ($this->mappingHash === null) {
                $this->forgetUploads();
            }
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

    private function validateFiles(): void
    {
        $this->validate([
            'files' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:'.intdiv(Import::MAX_BYTES, 1024)],
        ], [
            'files.required' => 'Choisissez au moins un fichier.',
            'files.max' => 'Dix fichiers au plus à la fois.',
            'files.*.max' => 'Un fichier dépasse la taille autorisée (5 Mo).',
        ]);
    }

    /**
     * @param  list<Import>  $started
     * @param  list<string>  $refused
     */
    private function readUploads(array &$started, array &$refused): void
    {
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

    public function mapAccounts(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        if ($this->mappingHash === null || count($this->sections) < 2) {
            throw ValidationException::withMessages(['files' => 'Choisissez d’abord un relevé multicomptes.']);
        }
        $this->validateFiles();
        if (count($this->files) !== 1 || ! $this->files[0] instanceof TemporaryUploadedFile) {
            throw ValidationException::withMessages(['files' => 'Choisissez de nouveau le fichier.']);
        }
        $file = $this->files[0];
        if (! $file->exists()) {
            $this->cancelMapping();
            throw ValidationException::withMessages(['files' => 'Le fichier temporaire n’est plus disponible : choisissez-le de nouveau.']);
        }
        $content = (string) $file->get();
        if (! hash_equals($this->mappingHash, hash('sha256', $content))) {
            $this->cancelMapping();
            throw ValidationException::withMessages(['files' => 'Le fichier a changé : choisissez-le de nouveau.']);
        }

        try {
            $sections = OfxReader::sections($content);
            $destinations = [];
            $used = [];
            foreach ($sections as $index => $section) {
                $target = $this->destinations[$index] ?? null;
                if ($target === 'ignore') {
                    continue;
                }
                $account = is_string($target) && Str::isUuid($target) ? Account::query()->active()->find($target) : null;
                if ($account === null || in_array($account->id, $used, true)) {
                    throw ValidationException::withMessages(['destinations' => 'Choisissez un compte en service distinct pour chaque relevé, ou ignorez-le.']);
                }
                Gate::authorize('update', $account);
                $used[] = $account->id;
                $destinations[$index] = $account;
            }
            if ($destinations === []) {
                throw ValidationException::withMessages(['destinations' => 'Choisissez au moins un compte à importer, ou annulez.']);
            }
            $name = $file->getClientOriginalName();
            DB::transaction(function () use ($sections, $destinations, $name) {
                foreach ($destinations as $index => $account) {
                    Import::start($account, 'Compte '.($index + 1).' — '.$name, $sections[$index]['content']);
                }
            });
        } catch (UnreadableStatement|DomainException $refusal) {
            $this->addError('destinations', $refusal->getMessage());

            return;
        }

        $this->cancelMapping();
        $this->notice = count($destinations).' relevé(s) reçu(s) : traitez-les un par un ci-dessus. Rien n’est encore écrit dans le registre.';
    }

    public function cancelMapping(): void
    {
        $this->forgetUploads();
        $this->reset('sections', 'mappingHash', 'destinations');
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
