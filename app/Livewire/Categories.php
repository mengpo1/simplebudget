<?php

namespace App\Livewire;

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The categories the signed-in user sees: the common ones of their household, which every member
 * may change, and their own private ones (docs/FINANCE.md R-17). They are created, renamed,
 * archived and brought back here; never removed, so that no line loses its category.
 *
 * Every category is found through the visibility filter: one that is not visible answers
 * "not found", whatever is done with its identifier.
 */
#[Layout('components.layout')]
#[Title('Catégories')]
class Categories extends Component
{
    /** @var array<string, mixed> name, kind, parent and sharing of the category to create, as the browser sends them: checked before any use */
    public array $entry = ['name' => '', 'kind' => 'expense', 'parent' => '', 'sharing' => 'common'];

    public ?string $renamingId = null;

    public string $newName = '';

    public bool $showArchived = false;

    public ?string $notice = null;

    public function add(): void
    {
        $this->begin();
        /** @var User $user */
        $user = Auth::user();
        // A form that lost its fields, or whose fields are no text, is refused like an empty one.
        $text = fn (string $field): string => is_string($value = Arr::get($this->entry, $field)) ? $value : '';
        $this->entry = ['name' => trim($text('name')), 'kind' => $text('kind'), 'parent' => $text('parent'), 'sharing' => $text('sharing')];
        $this->validate([
            'entry.name' => ['required', 'string', 'max:80'],
            'entry.kind' => ['required', Rule::enum(CategoryKind::class)],
            'entry.parent' => ['nullable', 'string'],
            'entry.sharing' => ['required', 'in:common,private'],
        ], ['entry.name.required' => 'Donnez un nom à la catégorie.']);

        $kind = CategoryKind::from($this->entry['kind']);
        $parent = $this->entry['parent'] === '' ? null : $this->category($this->entry['parent']);
        $common = $this->entry['sharing'] === 'common' && $user->household_id !== null;
        if ($parent !== null && ($parent->parent_id !== null || $parent->kind !== $kind || $parent->isArchived())) {
            throw ValidationException::withMessages(['entry.parent' => 'Choisissez une catégorie en service du même genre.']);
        }
        $this->refuseHomonym('entry.name', $this->entry['name'], $kind, $parent?->id);

        $category = new Category(['name' => $this->entry['name']]);
        $category->kind = $kind;
        $category->parent_id = $parent?->id;
        $category->household_id = $common ? $user->household_id : null;
        $category->user_id = $common ? null : $user->id;
        $this->attempt('entry.parent', fn () => $category->save());

        $this->entry['name'] = '';
        $this->notice = ($common ? 'Catégorie commune' : 'Catégorie privée')." « {$category->name} » créée.";
    }

    public function startRenaming(string $id): void
    {
        $this->begin();
        $category = $this->category($id);
        $this->renamingId = $category->id;
        $this->newName = $category->name;
    }

    public function rename(): void
    {
        $this->begin();
        $category = $this->category($this->renamingId);
        $this->newName = trim($this->newName);
        $this->validate(['newName' => ['required', 'string', 'max:80']], ['newName.required' => 'Donnez un nom à la catégorie.']);
        if (mb_strtolower($this->newName) !== mb_strtolower($category->name)) {
            $this->refuseHomonym('newName', $this->newName, $category->kind, $category->parent_id);
        }
        $category->update(['name' => $this->newName]);

        $this->reset('renamingId', 'newName');
        $this->notice = 'Catégorie renommée : les opérations qui la portent la suivent.';
    }

    /**
     * Takes a category, and its sub-categories, out of the choices. The lines that carry them keep them.
     */
    public function archive(string $id): void
    {
        $this->begin();
        $category = $this->category($id);
        DB::transaction(function () use ($category) {
            $now = now();
            Category::query()->inService()->where(fn ($set) => $set->whereKey($category->id)->orWhere('parent_id', $category->id))
                ->get()->each(fn (Category $each) => $each->forceFill(['archived_at' => $now])->save());
        });
        $this->notice = "« {$category->name} » archivée : elle n’est plus proposée, et les opérations qui la portent la gardent.";
    }

    /**
     * Brings a category back, with its own category if that one was archived too.
     */
    public function bringBack(string $id): void
    {
        $this->begin();
        $category = $this->category($id);
        DB::transaction(function () use ($category) {
            foreach (array_filter([$category, $category->parent]) as $each) {
                $each->forceFill(['archived_at' => null])->save();
            }
        });
        $this->notice = "« {$category->name} » est de nouveau proposée.";
    }

    public function render(): View
    {
        /** @var User $user */
        $user = Auth::user();
        $all = Category::query()->orderBy('name')->get();
        // Archived ones are hidden unless asked for — but not the category of a sub-category still in
        // service: a private one stays in use when another member archives the common category above it.
        $categories = $this->showArchived ? $all : $all->filter(fn (Category $category) => ! $category->isArchived()
            || $all->contains(fn (Category $sub) => $sub->parent_id === $category->id && ! $sub->isArchived()));

        return view('livewire.categories', [
            'tree' => collect(CategoryKind::cases())->mapWithKeys(fn (CategoryKind $kind) => [$kind->value => $categories
                ->where('kind', $kind)->whereNull('parent_id')->values()
                ->map(fn (Category $top) => [$top, $categories->where('parent_id', $top->id)->values()])]),
            'parents' => Category::query()->inService()->whereNull('parent_id')->where('kind', (is_string($kind = Arr::get($this->entry, 'kind')) ? CategoryKind::tryFrom($kind) : null) ?? CategoryKind::Expense)->orderBy('name')->get(),
            'hasHousehold' => $user->household_id !== null,
            'archivedCount' => Category::query()->whereNotNull('archived_at')->count(),
        ]);
    }

    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }

    /** A category the current user sees, or "not found". */
    private function category(?string $id): Category
    {
        $category = is_string($id) && Str::isUuid($id) ? Category::query()->with('parent')->find($id) : null;
        abort_if($category === null, 404);

        return $category;
    }

    /** Two categories in service under the same heading do not share a name: a choice must be clear. */
    private function refuseHomonym(string $field, string $name, CategoryKind $kind, ?string $parentId): void
    {
        $taken = Category::query()->inService()->where('kind', $kind)->where('parent_id', $parentId)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists();
        if ($taken) {
            throw ValidationException::withMessages([$field => 'Une catégorie en service porte déjà ce nom à cet endroit.']);
        }
    }

    private function attempt(string $field, callable $change): void
    {
        try {
            $change();
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages([$field => $refusal->getMessage()]);
        }
    }
}
