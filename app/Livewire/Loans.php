<?php

namespace App\Livewire;

use App\Enums\Frequency;
use App\Finance\Money;
use App\Imports\CsvReader;
use App\Imports\UnreadableStatement;
use App\Livewire\Concerns\ParsesAmounts;
use App\Loans\Overview;
use App\Loans\ScheduleImport;
use App\Models\Account;
use App\Models\Import;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\LoanObservation;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Loans (REQ-20, AD-022, AD-024): the loans of the accounts the reader sees, and for one of them
 * its figures — what was really paid apart from what is estimated, and what is left to repay, each
 * value with its name and where it comes from —, its whole repayment schedule, the payment set
 * against each instalment, what its lender said was left to repay on given days, the schedule of
 * the lender imported from a file, corrections by hand, an early repayment, and who decided what.
 *
 * Nothing is computed here (App\Loans\Amortisation, App\Loans\Overview) and every rule is in
 * App\Models\Loan. Every loan, instalment, observation and line is found through the visibility
 * filter — what is not visible answers "not found" — and nothing here ever writes a line of the
 * register: an instalment is no transaction, paying one is a relation with a line that is already
 * there, and an observation is an amount read in a document of the lender.
 */
#[Layout('components.layout')]
#[Title('Crédits')]
class Loans extends Component
{
    use ParsesAmounts, WithFileUploads;

    private const BLANK = [
        'account' => '', 'name' => '', 'lender' => '', 'principal' => '', 'rate' => '', 'instalments' => '', 'frequency' => 'monthly',
        'payment' => '', 'insurance' => '', 'fees' => '', 'started_on' => '', 'first_due_on' => '', 'followed_from' => '',
    ];

    /** The loan whose figures and schedule are shown. */
    #[Url(as: 'detail')]
    public string $openId = '';

    /** Whether the whole schedule of the open loan is listed, beyond what waits and the instalments around today (DESIGN.md §10.7). */
    public bool $wholeSchedule = false;

    /** A schedule longer than this shows what waits and SCHEDULE_AROUND instalments each side of today, the rest on demand. */
    public const SCHEDULE_SHORT = 24;

    public const SCHEDULE_AROUND = 6;

    /** '' when no loan is being entered or corrected, 'new' for a new one, or the identifier of the one corrected. */
    public string $editing = '';

    /** @var array<string, mixed> the terms of a loan, as the browser sends them */
    public array $form = self::BLANK;

    /** The instalment being corrected, and its day and four parts as the browser sends them. */
    public string $correctingId = '';

    /** @var array<string, mixed> */
    public array $part = ['due_on' => '', 'principal' => '', 'interest' => '', 'insurance' => '', 'fees' => ''];

    /** The instalment for which the lines to choose from are listed. */
    public string $matchingId = '';

    /** @var array<string, mixed> an early repayment: its day, the principal repaid and fees, as the browser sends them */
    public array $early = ['on' => '', 'principal' => '', 'fees' => ''];

    /** The observation being corrected; '' while the form enters a new one. */
    public string $observingId = '';

    /** @var array<string, mixed> what the lender said was left to repay: the day and the amount, as the browser sends them */
    public array $observation = ['on' => '', 'principal' => ''];

    /** @var mixed the schedule of the lender, while it is being imported: an uploaded file, erased once confirmed or given up */
    public $file = null;

    /** Where the import stands: '' (no file), 'columns' (how to read it) or 'preview' (what was read). */
    public string $step = '';

    /** @var array<string, mixed> how to read the file (App\Loans\ScheduleImport), as form fields */
    public array $settings = [];

    /** The mark of the preview last shown: what is confirmed is what was seen. */
    #[Locked]
    public string $previewed = '';

    public ?string $notice = null;

    public function mount(): void
    {
        if (! mb_check_encoding($this->openId, 'UTF-8')) {
            $this->openId = '';
        }
    }

    /**
     * A browser sends texts for these properties. An update that would leave one of them without a
     * value is no request of this page: it is answered "not found".
     */
    public function updating(string $property, mixed $value): void
    {
        abort_if($value === null && ! in_array($property, ['notice', 'file'], true), 404);
        // Another file takes the place of the one being imported: the first is erased, not left behind.
        if ($property === 'file') {
            $this->eraseUpload();
        }
    }

    /**
     * Opens the detail of a loan, or closes it. An identifier that names no loan of the reader opens nothing.
     */
    public function open(string $id): void
    {
        $this->wholeSchedule = false;
        $this->begin();
        $this->forgetUpload();
        $this->reset('correctingId', 'matchingId', 'part', 'early', 'observingId', 'observation');
        $this->openId = $id === $this->openId || ! Str::isUuid($id) ? '' : $id;
    }

    public function startCreating(): void
    {
        $this->begin();
        $this->editing = 'new';
        $this->form = self::BLANK;
    }

    public function startEditing(string $id): void
    {
        $loan = $this->loan($id);
        $this->editing = $loan->id;
        $this->form = [
            'account' => $loan->account_id, 'name' => $loan->name, 'lender' => (string) $loan->lender,
            'principal' => $this->plain($loan->principal_cents), 'rate' => self::rate($loan->rate_milli_percent), 'instalments' => (string) $loan->instalments,
            'frequency' => $loan->frequency->value, 'payment' => $loan->payment_given ? $this->plain($loan->payment_cents) : '',
            'insurance' => $this->plain($loan->insurance_cents), 'fees' => $this->plain($loan->fees_cents),
            'started_on' => $loan->started_on->toDateString(), 'first_due_on' => $loan->first_due_on->toDateString(), 'followed_from' => (string) $loan->followed_from?->toDateString(),
        ];
    }

    /**
     * A person enters a loan — its schedule is worked out at once — or corrects the terms of one:
     * nothing of its schedule is then worked out again without being asked for.
     */
    public function save(): void
    {
        $this->begin();
        abort_if($this->editing === '', 404);
        if ($this->editing !== 'new') {
            $loan = $this->loan($this->editing);
            $terms = $this->terms();
            $this->attempt(fn () => $loan->amend($terms));
            $this->notice = "« {$loan->name} » est modifié. Son échéancier n’a pas été recalculé : demandez-le par « Recalculer l’échéancier » si les nouvelles conditions doivent s’y lire.";
        } else {
            $chosen = Arr::get($this->form, 'account');
            $account = is_string($chosen) && Str::isUuid($chosen) ? Account::query()->active()->find($chosen) : null;
            if ($account === null) {
                throw ValidationException::withMessages(['form.account' => 'Choisissez le compte en service sur lequel les échéances sont prélevées.']);
            }
            Gate::authorize('update', $account);
            $terms = $this->terms();
            $loan = $this->attempt(fn () => Loan::open($account, $terms));
            $this->openId = $loan->id;
            $closing = $this->closing($loan);
            $this->notice = "« {$loan->name} » est créé avec un échéancier calculé de ".$loan->schedule()->count().' échéance(s) : une estimation, à remplacer par l’échéancier du prêteur si vous l’avez. Aucune opération n’est créée.'
                .($closing === null ? '' : " Sa dernière échéance, {$closing}.");
        }
        $this->editing = '';
        $this->form = self::BLANK;
    }

    public function cancel(): void
    {
        $this->begin();
        $this->reset('editing', 'form', 'correctingId', 'part', 'matchingId', 'observingId', 'observation');
    }

    /**
     * The one way a schedule is worked out again: whole, or after one instalment that is kept.
     */
    public function recalculate(string $loanId, string $afterId = ''): void
    {
        $loan = $this->loan($loanId);
        $after = $afterId === '' ? null : $this->instalment($afterId, $loan);
        $count = $this->attempt(fn () => $loan->recalculate($after));
        $closing = $count === 0 ? null : $this->closing($loan);
        $this->notice = ($after === null ? 'Échéancier recalculé en entier' : "Suite recalculée après l’échéance n° {$after->number}")
            ." : {$count} échéance(s) calculée(s), au taux et à l’échéance du crédit"
            .($closing === null ? '' : " ; la dernière, {$closing}")
            .'. C’est une estimation, pas l’échéancier de la banque.';
    }

    /**
     * The last instalment of a schedule repays what is left at the term of the loan: said with its
     * amount wherever a schedule was just worked out, so that one much larger than the others is
     * seen — as when the instalment typed in for the loan repays too little each time.
     */
    private function closing(Loan $loan): ?string
    {
        $last = $loan->schedule()->reorder('loan_instalments.number', 'desc')->first();

        return $last === null ? null : 'de '.Money::format($last->total()).' le '.$last->due_on->format('d/m/Y').', solde le capital';
    }

    public function startCorrecting(string $id): void
    {
        $instalment = $this->instalment($id);
        $this->correctingId = $instalment->id;
        $this->matchingId = '';
        $this->part = [
            'due_on' => $instalment->due_on->toDateString(), 'principal' => $this->plain($instalment->principal_cents), 'interest' => $this->plain($instalment->interest_cents),
            'insurance' => $this->plain($instalment->insurance_cents), 'fees' => $this->plain($instalment->fees_cents),
        ];
    }

    /**
     * A person corrects one instalment so that it tells what the lender charged.
     */
    public function correct(): void
    {
        $instalment = $this->instalment($this->correctingId);
        $text = fn (string $key): string => is_string($typed = Arr::get($this->part, $key)) ? trim($typed) : '';
        $this->part = ['due_on' => $text('due_on'), 'principal' => $text('principal'), 'interest' => $text('interest'), 'insurance' => $text('insurance'), 'fees' => $text('fees')];
        $this->validate(['part.due_on' => $this->day(upToToday: false)], ['part.due_on.*' => 'Indiquez la date de l’échéance.']);
        [$principal, $interest, $insurance, $fees] = array_map(fn (string $key) => $this->part[$key] === '' ? 0 : $this->cents("part.{$key}", $this->part[$key]), ['principal', 'interest', 'insurance', 'fees']);

        $this->attempt(fn () => $instalment->loan->correct($instalment, CarbonImmutable::parse($this->part['due_on']), $principal, $interest, $insurance, $fees));
        $this->reset('correctingId', 'part');
        $this->notice = "Échéance n° {$instalment->number} corrigée. Le capital restant dû des échéances suivantes est recalculé par soustraction ; leurs autres montants ne changent pas. Aucune opération bancaire n’est modifiée.";
    }

    /**
     * An early repayment: one instalment entered by hand, and the rest worked out again from what is left.
     */
    public function repayEarly(string $loanId): void
    {
        $loan = $this->loan($loanId);
        $text = fn (string $key): string => is_string($typed = Arr::get($this->early, $key)) ? trim($typed) : '';
        $this->early = ['on' => $text('on'), 'principal' => $text('principal'), 'fees' => $text('fees')];
        $this->validate(['early.on' => $this->day(upToToday: false), 'early.principal' => ['required', 'string']], ['early.on.*' => 'Indiquez la date du remboursement anticipé.', 'early.principal.required' => 'Indiquez le capital remboursé.']);
        $principal = $this->cents('early.principal', $this->early['principal']);
        $fees = $this->early['fees'] === '' ? 0 : $this->cents('early.fees', $this->early['fees']);
        $on = CarbonImmutable::parse($this->early['on']);

        $count = $this->attempt(fn () => $loan->repayEarly($on, $principal, $fees));
        $this->reset('early');
        $this->notice = 'Remboursement anticipé de '.Money::format($principal).' ajouté à l’échéancier le '.$on->format('d/m/Y')." ; suite recalculée à échéance constante : {$count} échéance(s). Aucune opération n’est créée : rapprochez-le de son paiement une fois celui-ci au registre.";
    }

    /**
     * Lists the lines to choose from for an instalment, or closes the list.
     */
    public function choose(string $id): void
    {
        $instalment = $this->instalment($id);
        $this->matchingId = $this->matchingId === $instalment->id ? '' : $instalment->id;
        $this->correctingId = '';
    }

    /**
     * A person says which line of the register paid an instalment. Nothing is written in the register.
     */
    public function match(string $instalmentId, string $lineId): void
    {
        $instalment = $this->instalment($instalmentId);
        $line = Str::isUuid($lineId) ? Transaction::query()->find($lineId) : null;
        abort_if($line === null, 404);
        $this->attempt(fn () => $instalment->loan->match($instalment, $line));
        $this->matchingId = '';
        $this->notice = "Échéance n° {$instalment->number} rapprochée de « {$line->label} » du ".$line->booked_on->format('d/m/Y').' ('.Money::format(-$line->amount_cents).'). Aucune opération n’est créée ni modifiée.';
    }

    public function unmatch(string $instalmentId): void
    {
        $instalment = $this->instalment($instalmentId);
        $this->attempt(fn () => $instalment->loan->unmatch($instalment));
        $this->notice = "Échéance n° {$instalment->number} détachée de son paiement. L’opération reste telle quelle au registre.";
    }

    public function startObserving(string $id): void
    {
        $observation = $this->observation($id);
        $this->observingId = $observation->id;
        $this->observation = ['on' => $observation->observed_on->toDateString(), 'principal' => $this->plain($observation->principal_cents)];
    }

    /**
     * A person enters what a document of the lender says was left to repay at the end of a day, or
     * corrects an observation already entered. Nothing is written in the register.
     */
    public function saveObservation(string $loanId): void
    {
        $loan = $this->loan($loanId);
        $corrected = $this->observingId === '' ? null : $this->observation($this->observingId, $loan);
        $text = fn (string $key): string => is_string($typed = Arr::get($this->observation, $key)) ? trim($typed) : '';
        $this->observation = ['on' => $text('on'), 'principal' => $text('principal')];
        $this->validate(['observation.on' => $this->day(), 'observation.principal' => ['required', 'string']], [
            'observation.on.before_or_equal' => 'Un constat porte sur aujourd’hui au plus tard : ce qui sera dû un jour à venir ne se constate pas.',
            'observation.on.*' => 'Indiquez la date du constat.',
            'observation.principal.required' => 'Indiquez le capital restant dû constaté.',
        ]);
        $principal = $this->cents('observation.principal', $this->observation['principal']);
        $on = CarbonImmutable::parse($this->observation['on']);

        $this->attempt(function () use ($loan, $corrected, $on, $principal): void {
            if ($corrected === null) {
                $loan->addObservation($on, $principal);
            } else {
                $loan->correctObservation($corrected, $on, $principal);
            }
        });
        $this->reset('observingId', 'observation');
        $this->notice = ($corrected === null ? 'Constat enregistré' : 'Constat corrigé').' : '.Money::format($principal).' de capital restant dû à la fin du '.$on->format('d/m/Y')
            .'. Seuls les paiements que la banque date après ce jour en sont déduits. Aucune opération n’est créée, et aucun total ne change.';
    }

    public function removeObservation(string $id): void
    {
        $observation = $this->observation($id);
        $this->attempt(fn () => $observation->loan->removeObservation($observation));
        $this->reset('observingId', 'observation');
        $this->notice = 'Constat du '.$observation->observed_on->format('d/m/Y').' retiré : le capital restant dû est relu sans lui. Ce qu’il disait reste dans les décisions du crédit.';
    }

    public function end(string $loanId): void
    {
        $loan = $this->loan($loanId);
        $this->attempt(fn () => $loan->end(CarbonImmutable::today()));
        $this->notice = "« {$loan->name} » est terminé : son échéancier et son historique sont conservés, et il n’est plus compté dans le capital restant dû. Il se rouvre à tout moment.";
    }

    public function reopen(string $loanId): void
    {
        $loan = $this->loan($loanId);
        $this->attempt(fn () => $loan->reopen());
        $this->notice = "« {$loan->name} » est rouvert.";
    }

    /**
     * Import, step 1: the file of the lender is received for the loan that is open. It is kept, as
     * an upload, only while its import lasts.
     */
    public function updatedFile(): void
    {
        $received = false;
        try {
            $this->loan($this->openId);
            $this->validate(['file' => ['required', 'file', 'max:'.intdiv(Import::MAX_BYTES, 1024)]], ['file.*' => 'Choisissez un fichier CSV de 5 Mo au plus.']);
            $content = $this->content();
            CsvReader::assertText($content);
            $this->settings = ScheduleImport::suggest($content);
            $this->step = 'columns';
            $received = true;
        } catch (UnreadableStatement $refusal) {
            throw ValidationException::withMessages(['file' => $refusal->getMessage()]);
        } finally {
            // Refused, or sent for a loan that is not the reader's: no uploaded copy outlives this request.
            if (! $received) {
                $this->forgetUpload();
            }
        }
    }

    /** The way to read the file changed: what the previous one said of it no longer holds. */
    public function updatedSettings(): void
    {
        $this->resetErrorBag('settings');
    }

    /**
     * Import, steps 2 to 3: reads the file as the form says, and shows what it holds. Nothing is written.
     */
    public function preview(): void
    {
        $this->begin();
        $loan = $this->loan($this->openId);
        abort_if($this->step === '', 404);
        $this->validate(['settings' => ['array'], 'settings.*' => ['nullable', 'string', 'max:255']]);
        try {
            ScheduleImport::read($this->content(), $this->settings, $loan);
        } catch (UnreadableStatement $refusal) {
            $this->step = 'columns';
            throw ValidationException::withMessages(['settings' => $refusal->getMessage()]);
        }
        $this->step = 'preview';
        $this->previewed = $this->mark($loan);
    }

    /** Back to step 2, to read the same file otherwise. */
    public function remap(): void
    {
        $this->begin();
        abort_if($this->step === '', 404);
        $this->step = 'columns';
        $this->previewed = '';
    }

    /**
     * Import, step 4: the schedule read takes the place of the one of the loan. Only what was shown
     * is confirmed; payments already set against instalments stay with the instalments due nearest.
     */
    public function confirmImport(): void
    {
        $this->begin();
        $loan = $this->loan($this->openId);
        abort_if($this->step !== 'preview', 404);
        try {
            $read = ScheduleImport::read($this->content(), $this->settings, $loan);
        } catch (UnreadableStatement $refusal) {
            $this->step = 'columns';
            throw ValidationException::withMessages(['settings' => $refusal->getMessage()]);
        }
        if ($this->previewed !== $this->mark($loan)) {
            $this->previewed = $this->mark($loan);
            throw ValidationException::withMessages(['settings' => 'Les réglages ont changé depuis la prévisualisation : vérifiez ce qui est lu ci-dessous, puis confirmez.']);
        }
        if ($read['blocking'] > 0) {
            throw ValidationException::withMessages(['settings' => "{$read['blocking']} ligne(s) ne peuvent pas être lues : rien n’est importé tant qu’elles ne le sont pas."]);
        }
        $parts = array_map(fn (array $row) => [
            'due_on' => (string) $row['due_on'], 'principal' => (int) $row['principal'], 'interest' => (int) $row['interest'],
            'insurance' => (int) $row['insurance'], 'fees' => (int) $row['fees'], 'balance' => (int) $row['balance'],
        ], $read['rows']);

        $kept = $this->attempt(fn () => $loan->replaceSchedule($parts));
        $this->forgetUpload();
        $this->reset('correctingId', 'matchingId');
        $detached = array_map(fn (array $old) => 'n° '.$old['number'].' du '.CarbonImmutable::parse($old['due_on'])->format('d/m/Y'), $kept['detached']);
        $this->notice = 'Échéancier du prêteur importé : '.count($parts).' échéance(s). Aucune opération n’est créée, et le fichier n’est pas conservé. '
            ."{$kept['kept']} paiement(s) déjà rapproché(s) conservé(s) sur l’échéance de date la plus proche."
            .($detached === [] ? '' : ' Détaché(s), faute d’échéance à 15 jours près : le paiement de l’ancienne échéance '.implode(', ', $detached).' — à rapprocher de nouveau.');
    }

    public function cancelImport(): void
    {
        $this->begin();
        $this->forgetUpload();
    }

    public function render(): View
    {
        $today = CarbonImmutable::today();
        $loans = Loan::query()->with('account')->orderBy('loans.name')->orderBy('loans.created_at')->orderBy('loans.id')->get();
        $open = $loans->firstWhere('id', $this->openId);
        $detail = $open === null ? null : Overview::of($open, $today, proposals: true);
        // The instalment whose lines are listed, when it is one of the loan that is open: any other identifier lists nothing.
        $matching = $detail === null ? null : collect($detail['rows'])->first(fn (array $row) => $row['instalment']->id === $this->matchingId);

        return view('livewire.loans', [
            'accounts' => Account::query()->active()->orderBy('name')->get(),
            'loans' => $loans->map(fn (Loan $loan) => ['loan' => $loan, 'figures' => $detail !== null && $loan->is($open) ? $detail['figures'] : Overview::of($loan, $today)['figures']]),
            'open' => $open,
            'edited' => $loans->firstWhere('id', $this->editing),
            'rows' => $detail === null ? [] : $detail['rows'],
            'figures' => $detail === null ? null : $detail['figures'],
            // What was observed of the loan that is open, latest first, each with who entered it.
            'observations' => $detail === null ? null : $detail['observations']->load('author')->reverse()->values(),
            'choices' => $matching === null ? null : Overview::choices($open, $matching['instalment']),
            'import' => $open === null ? null : $this->importing($open),
            'frequencies' => Loan::FREQUENCIES,
        ]);
    }

    /**
     * A rate as a person writes it: 3450 thousandths of a percent → "3,45".
     */
    public static function rate(int $milliPercent): string
    {
        $thousandths = rtrim(str_pad((string) ($milliPercent % 1000), 3, '0', STR_PAD_LEFT), '0');

        return intdiv($milliPercent, 1000).($thousandths === '' ? '' : ','.$thousandths);
    }

    /**
     * What the import shows at its step: the columns of the file to choose from, then what was read.
     *
     * @return array{columns: list<string>, read: ?array<string, mixed>}|null nothing when no import is going on
     */
    private function importing(Loan $loan): ?array
    {
        if ($this->step === '' || ! $this->file instanceof TemporaryUploadedFile) {
            return null;
        }
        try {
            $content = $this->content();

            return ['columns' => ScheduleImport::columns($content, $this->settings), 'read' => $this->step === 'preview' ? ScheduleImport::read($content, $this->settings, $loan) : null];
        } catch (UnreadableStatement $refusal) {
            $this->addError('settings', $refusal->getMessage());

            return ['columns' => [], 'read' => null];
        }
    }

    /** The file being imported, as it was received. */
    private function content(): string
    {
        if (! $this->file instanceof TemporaryUploadedFile) {
            throw new UnreadableStatement('Le fichier n’est plus disponible : choisissez-le de nouveau.');
        }
        $content = (string) $this->file->get();
        if ($content === '' || strlen($content) > Import::MAX_BYTES) {
            throw new UnreadableStatement($content === '' ? 'Ce fichier est vide.' : 'Ce fichier dépasse la taille autorisée (5 Mo).');
        }

        return $content;
    }

    /** What a preview showed: this file, read with these settings, for this loan. */
    private function mark(Loan $loan): string
    {
        return hash('sha256', $loan->id."\n".json_encode($this->settings)."\n".$this->content());
    }

    /**
     * Erases the uploaded copy and the note Livewire keeps beside it: the file of a lender is not kept.
     */
    private function forgetUpload(): void
    {
        $this->eraseUpload();
        $this->reset('file', 'step', 'settings', 'previewed');
    }

    private function eraseUpload(): void
    {
        if ($this->file instanceof TemporaryUploadedFile) {
            $this->file->delete();
            FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($this->file->getFilename().'.json', false));
        }
    }

    /**
     * The terms typed in the form, converted exactly; what cannot be read is refused on its field.
     *
     * @return array{name: string, lender: ?string, principal_cents: int, started_on: string, rate_milli_percent: int, instalments: int, frequency: string, payment_cents: ?int, insurance_cents: int, fees_cents: int, first_due_on: string, followed_from: ?string}
     */
    private function terms(): array
    {
        $text = fn (string $key): string => is_string($typed = Arr::get($this->form, $key)) ? trim($typed) : '';
        $this->form = array_combine(array_keys(self::BLANK), array_map($text, array_keys(self::BLANK)));
        $this->validate([
            'form.name' => ['required', 'string', 'max:80'],
            'form.lender' => ['nullable', 'string', 'max:80'],
            'form.principal' => ['required', 'string'],
            'form.rate' => ['required', 'string', 'regex:/^\d{1,3}(?:[.,]\d{1,3})?$/'],
            'form.instalments' => ['required', 'string', 'regex:/^\d{1,3}$/'],
            'form.frequency' => ['required', Rule::in(array_map(fn (Frequency $frequency) => $frequency->value, Loan::FREQUENCIES))],
            'form.started_on' => $this->day(upToToday: false),
            'form.first_due_on' => $this->day(upToToday: false),
            'form.followed_from' => ['nullable', ...array_slice($this->day(upToToday: false), 1)],
        ], [
            'form.name.required' => 'Donnez un nom au crédit.',
            'form.principal.required' => 'Indiquez le capital emprunté.',
            'form.rate.*' => 'Taux invalide : un pourcentage annuel à trois décimales au plus, par exemple 3,45.',
            'form.instalments.*' => 'Indiquez le nombre d’échéances, de 1 à '.Loan::MAX_INSTALMENTS.'.',
            'form.started_on.*' => 'Indiquez la date du prêt.',
            'form.first_due_on.*' => 'Indiquez la date de la première échéance.',
            'form.followed_from.*' => 'Date de début du suivi invalide.',
        ]);
        [$units, $thousandths] = [...explode(',', str_replace('.', ',', $this->form['rate'])), ''];

        return [
            'name' => $this->form['name'],
            'lender' => $this->form['lender'] === '' ? null : $this->form['lender'],
            'principal_cents' => $this->cents('form.principal', $this->form['principal']),
            'started_on' => $this->form['started_on'],
            'rate_milli_percent' => (int) $units * 1000 + (int) str_pad($thousandths, 3, '0'),
            'instalments' => (int) $this->form['instalments'],
            'frequency' => $this->form['frequency'],
            'payment_cents' => $this->form['payment'] === '' ? null : $this->cents('form.payment', $this->form['payment']),
            'insurance_cents' => $this->form['insurance'] === '' ? 0 : $this->cents('form.insurance', $this->form['insurance']),
            'fees_cents' => $this->form['fees'] === '' ? 0 : $this->cents('form.fees', $this->form['fees']),
            'first_due_on' => $this->form['first_due_on'],
            'followed_from' => $this->form['followed_from'] === '' ? null : $this->form['followed_from'],
        ];
    }

    /** Clears what the previous action left on screen. */
    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }

    /** A loan the current user sees and may decide about, or "not found". */
    private function loan(string $id): Loan
    {
        $this->begin();
        $loan = Str::isUuid($id) ? Loan::query()->with('account')->find($id) : null;
        abort_if($loan === null || $loan->account === null, 404);
        Gate::authorize('update', $loan->account);

        return $loan;
    }

    /** An instalment of a loan the current user sees and may decide about — of that loan, when one is given — or "not found". */
    private function instalment(string $id, ?Loan $of = null): LoanInstalment
    {
        $this->begin();
        $instalment = Str::isUuid($id) ? LoanInstalment::query()->with('loan.account')->find($id) : null;
        abort_if($instalment === null || $instalment->loan === null || $instalment->loan->account === null || ($of !== null && ! $instalment->loan->is($of)), 404);
        Gate::authorize('update', $instalment->loan->account);

        return $instalment;
    }

    /** An observation of a loan the current user sees and may decide about — of that loan, when one is given — or "not found". */
    private function observation(string $id, ?Loan $of = null): LoanObservation
    {
        $this->begin();
        $observation = Str::isUuid($id) ? LoanObservation::query()->with('loan.account')->find($id) : null;
        abort_if($observation === null || $observation->loan === null || $observation->loan->account === null || ($of !== null && ! $observation->loan->is($of)), 404);
        Gate::authorize('update', $observation->loan->account);

        return $observation;
    }

    /**
     * Runs what the rules may refuse, and shows the refusal on the page.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function attempt(Closure $change): mixed
    {
        try {
            return $change();
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['loans' => $refusal->getMessage()]);
        }
    }
}
