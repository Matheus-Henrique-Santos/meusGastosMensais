<?php

use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Livewire\Categories\CategoryManager;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\User;
use App\Support\FieldError;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
});

it('builds stable error ids from validation keys', function () {
    expect(FieldError::id('form.amount'))->toBe('erro-form-amount')
        ->and(FieldError::id('form.items.0.value'))->toBe('erro-form-items-0-value');
});

it('describes a field by its hint always and by its error only while invalid', function () {
    $errors = (new ViewErrorBag)->put('default', new MessageBag(['income' => 'Valor inválido.']));

    expect(FieldError::attributes(null, 'income'))->toBe('')
        ->and(FieldError::attributes(new ViewErrorBag, 'income', 'loan-income-hint'))->toBe('aria-describedby="loan-income-hint"')
        ->and(FieldError::attributes($errors, 'income'))->toBe('aria-invalid="true" aria-describedby="erro-income"')
        ->and(FieldError::attributes($errors, 'income', 'loan-income-hint'))->toBe('aria-invalid="true" aria-describedby="loan-income-hint erro-income"');
});

it('ties every field error in the views to an id the field points to', function () {
    $problems = [];

    foreach (File::allFiles(resource_path('views')) as $file) {
        $view = $file->getContents();

        if (str_ends_with($file->getRelativePathname(), 'components/input.blade.php')) {
            continue; // the shared input wires its own "<name>-error" id
        }

        foreach (preg_split('/\R/', $view) as $number => $line) {
            if (str_contains($line, 'class="field-error') && ! str_contains($line, 'FieldError::id(')) {
                $problems[] = $file->getRelativePathname().':'.($number + 1).' error message without id';
            }

            if (str_contains($line, 'aria-invalid="true" @enderror')) {
                $problems[] = $file->getRelativePathname().':'.($number + 1).' aria-invalid without aria-describedby';
            }
        }

        preg_match_all('/@invalid\((.+?)\)(?=[\s>])/', $view, $fields);

        foreach ($fields[1] as $arguments) {
            $key = trim(explode(',', $arguments)[0]);

            if (! str_contains($view, "FieldError::id({$key})")) {
                $problems[] = $file->getRelativePathname()." field {$key} points to a missing error";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('links invalid fields of the entry form to their messages', function () {
    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->call('create')
        ->set('form.description', '')
        ->set('form.amount', '')
        ->call('save')
        ->assertHasErrors(['form.amount'])
        ->assertSeeHtml('aria-invalid="true" aria-describedby="erro-form-amount"')
        ->assertSeeHtml('id="erro-form-amount"')
        ->assertSeeHtml('role="radiogroup"');
});

it('describes the paid toggle and the row actions with the entry they act on', function () {
    app(Ledger::class)->save($this->user, new Entry(TransactionType::Expense, Money::parse('80,00'), CarbonImmutable::parse('2026-12-04'), 'Farmácia', $this->account->id, paid: false));

    Livewire::actingAs($this->user)->test(TransactionList::class)
        ->assertSeeHtml('aria-pressed="false"')
        ->assertSeeHtml('aria-label="Pendente: Farmácia"')
        ->assertSeeHtml('aria-label="Editar Farmácia"')
        ->assertSeeHtml('aria-label="Excluir Farmácia"');
});

it('links the category kind error to the radio group', function () {
    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('create')
        ->set('form.name', 'Pets')
        ->set('form.kind', 'nao-existe')
        ->call('save')
        ->assertHasErrors(['form.kind'])
        ->assertSeeHtml('aria-invalid="true" aria-describedby="erro-form-kind"');
});

it('shows a visible label for the household name', function () {
    $this->actingAs($this->user)->get(route('households.index'))
        ->assertOk()
        ->assertSee('<label for="household-name" class="field-label">Nome da família</label>', escape: false);
});

it('has the notice in Portuguese for a page that expired while open, last in the page', function () {
    $this->actingAs($this->user)->get(route('categories.index'))
        ->assertOk()
        ->assertSee('<div id="session-expired" role="alert" hidden', false)
        ->assertSee('Esta página expirou.')
        ->assertSeeInOrder(['</main>', 'id="session-expired"'], false);
});
