<?php

use App\Finance\Dashboard\DashboardReport;
use App\Finance\MonthlySummary;
use App\Livewire\Cards\CardInvoices;
use App\Livewire\Imports\ImportStatement;
use App\Livewire\Transactions\TransactionList;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
});

function statementUpload(string $fixture, ?string $name = null): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name ?? $fixture, (string) file_get_contents(base_path("tests/Fixtures/statements/{$fixture}")));
}

it('sends guests to the login page', function () {
    $this->get(route('imports.index'))->assertRedirect(route('login'));
});

it('shows the import page from the menu', function () {
    $this->actingAs($this->user)->get(route('imports.index'))
        ->assertOk()
        ->assertSee('Importar extrato')
        ->assertSee('Nenhuma importação ainda.');
});

it('previews an OFX file and imports only after confirmation', function () {
    $component = Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', statementUpload('extrato-sgml.ofx'))
        ->assertSet('format', 'ofx')
        ->call('analyze')
        ->assertHasNoErrors()
        ->assertSet('step', 'preview')
        ->assertSee('COMPRA CARTÃO PADARIA SÃO JOÃO')
        ->assertSee('3 lançamentos novos');

    expect(Transaction::query()->count())->toBe(0);

    $component->call('confirm')
        ->assertSet('step', 'upload')
        ->assertSet('notice', '3 lançamentos importados em Corrente.')
        ->assertSee('extrato-sgml.ofx');

    expect(Transaction::query()->where('account_id', $this->account->id)->count())->toBe(3);
});

it('marks lines already imported and does not write them again', function () {
    $import = fn () => Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', statementUpload('extrato-sgml.ofx'))
        ->call('analyze');

    $import()->call('confirm');

    $import()
        ->assertSee('Tudo já foi importado: nenhum lançamento novo neste arquivo.')
        ->assertSee('As 3 linhas já existem na conta ou não têm valor.')
        ->assertDontSee('0 lançamentos novos')
        ->assertSee('Já importado')
        ->call('confirm')
        ->assertSet('notice', 'Nada novo: os lançamentos deste arquivo já estavam na conta ou foram excluídos por você.');

    expect(Transaction::query()->count())->toBe(3);
});

it('does not bring back a line the person deleted, and says so in the preview', function () {
    $import = fn () => Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', statementUpload('extrato-sgml.ofx'))
        ->call('analyze');

    $import()->assertDontSee('Excluído por você')->call('confirm');

    $deleted = Transaction::query()->orderBy('id')->firstOrFail();
    Livewire::test(TransactionList::class)->call('delete', $deleted->id)->assertHasNoErrors();

    $import()
        ->assertSee('Excluído por você')
        ->assertSee('Já importado')
        ->assertSee('O que você excluiu antes não volta com o arquivo.')
        ->call('confirm');

    expect(Transaction::query()->count())->toBe(2)
        ->and(Transaction::query()->where('import_key', $deleted->import_key)->exists())->toBeFalse();

    // Another account importing the same file is not affected.
    $other = Account::factory()->for($this->user)->create();
    Livewire::test(ImportStatement::class)
        ->set('accountId', (string) $other->id)
        ->set('file', statementUpload('extrato-sgml.ofx'))
        ->call('analyze')
        ->call('confirm');

    expect(Transaction::query()->where('account_id', $other->id)->count())->toBe(3);
});

it('maps CSV columns, guessing them from the header', function () {
    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', statementUpload('extrato-latin1.csv'))
        ->assertSet('format', 'csv')
        ->assertSet('step', 'mapping')
        ->assertSet('columns', ['Data', 'Histórico', 'Valor', 'Saldo'])
        ->assertSet('dateColumn', '0')
        ->assertSet('descriptionColumn', '1')
        ->assertSet('amountColumn', '2')
        ->call('analyze')
        ->assertSet('step', 'preview')
        ->assertSee('Supermercado Bom Preço')
        ->call('confirm');

    expect(Transaction::query()->orderBy('id')->pluck('description')->all())
        ->toBe(['Supermercado Bom Preço', 'Pix recebido', 'Café', 'Café']);
});

it('pays the card invoice with the payment read from its statement, without calling it income', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create(['name' => 'Cartão Azul']);

    $import = fn (string $csv) => Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $card->id)
        ->set('file', UploadedFile::fake()->createWithContent('cartao.csv', "Data;Histórico;Valor\n".$csv))
        ->call('analyze')
        ->assertHasNoErrors()
        ->call('confirm')
        ->assertHasNoErrors();

    // Two invoices owing: 11/2026 (closed on 03/11) and 12/2026 (closed on 03/12).
    $import("20/10/2026;Mercado;-400,00\n01/12/2026;Notebook;-1500,00\n09/11/2026;PAGAMENTO RECEBIDO;400,00\n"
        ."09/12/2026;Pagto. debito em conta;1000,00\n15/12/2026;Estorno de pagamento duplicado;20,00");

    $card12 = Livewire::test(CardInvoices::class, ['accountId' => $card->id])
        ->call('select', '2026-11')->assertSeeHtml('data-status>Paga<')
        ->call('select', '2026-12')->assertSeeHtml('data-status>Vencida<')->assertSeeHtml('data-remaining>R$ 500,00<');

    $import('12/12/2026;PGTO FATURA;500,00');

    $card12->call('select', '2026-12')->assertSeeHtml('data-status>Paga<')
        // The refund stays on the invoice open on its date.
        ->call('select', '2027-01')->assertSeeHtml('data-total>-R$ 20,00<');

    // The refund lowers the month's expenses; what paid the invoice counts in neither total.
    $overview = app(DashboardReport::class)->for($this->user);
    expect([$overview->income->cents, $overview->expenses->cents])->toBe([0, 148000]);

    $list = Livewire::test(TransactionList::class)
        ->assertViewHas('summary', fn (MonthlySummary $summary) => $summary->income->isZero() && $summary->expenses->cents === -148000);

    // Renamed and with its date corrected, it is still the payment of that invoice.
    $list->call('edit', Transaction::query()->where('description', 'PGTO FATURA')->sole()->id)
        ->set('form.description', 'Quitei dezembro')
        ->set('form.occurredOn', '2026-12-13')
        ->call('save')
        ->assertHasNoErrors()
        ->assertViewHas('summary', fn (MonthlySummary $summary) => $summary->expenses->cents === -148000);

    expect(app(DashboardReport::class)->for($this->user)->expenses->cents)->toBe(148000);

    Livewire::test(CardInvoices::class, ['accountId' => $card->id])
        ->call('select', '2026-12')->assertSeeHtml('data-status>Paga<');
});

it('draws the cash flow of a month with more refunds than purchases', function () {
    $card = Account::factory()->for($this->user)->creditCard(closingDay: 3, dueDay: 10)->create();

    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $card->id)
        ->set('file', UploadedFile::fake()->createWithContent('cartao.csv', "Data;Histórico;Valor\n".today()->format('d/m/Y').';Estorno loja;80,00'))
        ->call('analyze')
        ->call('confirm')
        ->assertHasNoErrors();

    $this->get(route('dashboard'))->assertOk()->assertSee('-R$ 80,00')->assertDontSee('height="-', false);
});

it('explains what is wrong with the file or the mapping', function () {
    $component = Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $this->account->id)
        ->set('file', statementUpload('extrato-latin1.csv'))
        ->set('amountColumn', '0')
        ->call('analyze')
        ->assertHasErrors(['amountColumn' => 'Cada informação precisa vir de uma coluna diferente.'])
        ->set('amountColumn', '1')
        ->set('descriptionColumn', '2')
        ->call('analyze')
        ->assertHasErrors('file')
        ->assertSet('step', 'mapping');

    // Parser messages contain ":", which assertHasErrors would read as a rule with parameters.
    expect($component->errors()->first('file'))->toBe('Linha 2: valor inválido "Supermercado Bom Preço".');

    $component->set('file', UploadedFile::fake()->createWithContent('quebrado.ofx', "OFXHEADER:100\n<OFX><STMTTRN><DTPOSTED>2026<TRNAMT>1</STMTTRN></OFX>"))
        ->call('analyze');

    expect($component->errors()->first('file'))->toBe('Lançamento 1: a data (DTPOSTED) está ausente ou é inválida.');

    $component->set('file', UploadedFile::fake()->create('foto.png', 10))
        ->assertHasErrors(['file' => 'Envie um arquivo .ofx ou .csv.']);

    expect(Transaction::query()->count())->toBe(0);
});

it('only imports into active accounts of the signed in user', function (string $case) {
    $account = $case === 'archived'
        ? Account::factory()->for($this->user)->archived()->create()
        : Account::factory()->create();

    Livewire::actingAs($this->user)->test(ImportStatement::class)
        ->set('accountId', (string) $account->id)
        ->set('file', statementUpload('extrato-sgml.ofx'))
        ->call('analyze')
        ->assertHasErrors(['accountId' => 'Escolha uma das suas contas ativas.'])
        ->assertSet('step', 'upload')
        ->assertDontSee($account->name);

    expect(Transaction::query()->count())->toBe(0);
})->with(['archived', 'someone else']);
