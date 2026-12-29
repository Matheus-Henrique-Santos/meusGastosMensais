<?php

use App\Enums\ConnectionStatus;
use App\Livewire\Banking\BankConnections;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Transaction;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create(['name' => 'Corrente']);
});

it('sends guests to the login page', function () {
    $this->get(route('banking.index'))->assertRedirect(route('login'));
});

it('shows the page with the demo provider', function () {
    $this->actingAs($this->user)->get(route('banking.index'))
        ->assertOk()
        ->assertSee('Nenhum banco conectado')
        ->assertSee('Conectar Banco Demonstração');
});

it('connects, links an account and syncs its movements', function () {
    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->call('connect', 'demo')
        ->assertSet('problem', null)
        ->assertSee('Banco Demonstração · Conta corrente')
        ->assertSee('Banco Demonstração · Poupança');

    $connection = BankConnection::query()->sole();
    $link = $connection->links()->where('external_account_id', 'checking')->sole();

    expect([$connection->user_id, $connection->status])->toBe([$this->user->id, ConnectionStatus::Active]);

    $component->call('link', $link->id, (string) $this->account->id)
        ->assertSet('notice', 'Banco Demonstração · Conta corrente → Corrente. Os lançamentos chegam na próxima sincronização.')
        ->call('sync', $connection->id)
        ->assertSee('Sincronizado em');

    expect(Transaction::query()->where('account_id', $this->account->id)->count())->toBeGreaterThan(10)
        ->and($link->fresh()->synced_through)->not->toBeNull();
});

it('refuses to link an account of someone else, an archived one or one already fed', function () {
    $connection = BankConnection::factory()->for($this->user)->create();
    $checking = $connection->links()->create(['external_account_id' => 'checking', 'name' => 'CC', 'mask' => '1']);
    $savings = $connection->links()->create(['external_account_id' => 'savings', 'name' => 'PP', 'mask' => '2']);

    $component = Livewire::actingAs($this->user)->test(BankConnections::class);

    $component->call('link', $checking->id, (string) Account::factory()->create()->id)
        ->assertSet('problem', 'Escolha uma das suas contas ativas.');
    $component->call('link', $checking->id, (string) Account::factory()->for($this->user)->archived()->create()->id)
        ->assertSet('problem', 'Escolha uma das suas contas ativas.');

    $component->call('link', $checking->id, (string) $this->account->id)->assertSet('problem', null);
    $component->call('link', $savings->id, (string) $this->account->id)
        ->assertSet('problem', 'A conta Corrente já recebe outra conta do banco.');

    expect($savings->fresh()->account_id)->toBeNull();

    $component->call('link', $checking->id, '')->assertSet('problem', null);

    expect($checking->fresh()->account_id)->toBeNull();
});

it('hides connections of other people behind a 404', function () {
    $other = BankConnection::factory()->create();
    $link = $other->links()->create(['external_account_id' => 'checking', 'name' => 'CC', 'mask' => '1']);

    Livewire::actingAs($this->user)->test(BankConnections::class)->call('sync', $other->id)->assertNotFound();
    Livewire::actingAs($this->user)->test(BankConnections::class)->call('disconnect', $other->id)->assertNotFound();
    Livewire::actingAs($this->user)->test(BankConnections::class)->call('link', $link->id, (string) $this->account->id)->assertNotFound();

    expect($other->fresh()->status)->toBe(ConnectionStatus::Active)
        ->and($link->fresh()->account_id)->toBeNull();
});

it('disconnects, frees the accounts and keeps what was imported', function () {
    $component = Livewire::actingAs($this->user)->test(BankConnections::class)->call('connect', 'demo');
    $connection = BankConnection::query()->sole();
    $link = $connection->links()->where('external_account_id', 'checking')->sole();

    $component->call('link', $link->id, (string) $this->account->id)->call('sync', $connection->id);
    $imported = Transaction::query()->count();

    $component->call('disconnect', $connection->id)
        ->assertSet('notice', 'Conexão encerrada. Os lançamentos já importados continuam nas suas contas.')
        ->call('sync', $connection->id)
        ->assertSet('problem', 'Esta conexão foi encerrada. Conecte o banco de novo para voltar a sincronizar.');

    expect($connection->fresh()->status)->toBe(ConnectionStatus::Disconnected)
        ->and($link->fresh()->account_id)->toBeNull()
        ->and(Transaction::query()->count())->toBe($imported);
});

it('shows the provider error on a failing connection', function () {
    BankConnection::factory()->for($this->user)->create(['status' => ConnectionStatus::Failing])
        ->forceFill(['last_error' => 'Consentimento expirado.'])->save();

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('Com erro')
        ->assertSee('Consentimento expirado.');
});

it('folds closed connections away and takes one off the list, keeping what it brought', function () {
    $component = Livewire::actingAs($this->user)->test(BankConnections::class)->call('connect', 'demo');
    $closed = BankConnection::query()->sole();
    $link = $closed->links()->where('external_account_id', 'checking')->sole();
    $component->call('link', $link->id, (string) $this->account->id)->call('sync', $closed->id)->call('disconnect', $closed->id);
    $imported = Transaction::query()->where('account_id', $this->account->id)->count();

    $active = BankConnection::factory()->for($this->user)->create();
    $other = BankConnection::factory()->for($this->user)->create(['status' => ConnectionStatus::Disconnected]);

    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSeeHtml('data-closed-connections')
        ->assertSee('2 conexões encerradas');

    // The active one comes before the folded list.
    $html = $component->html();
    expect(strpos($html, "connection-{$active->id}"))->toBeLessThan(strpos($html, 'data-closed-connections'))
        ->and(strpos($html, 'data-closed-connections'))->toBeLessThan(strpos($html, "connection-{$closed->id}"));

    $component->call('archive', $closed->id)
        ->assertSet('problem', null)
        ->assertSet('notice', 'Banco Demonstração saiu da lista. Os lançamentos que vieram dela continuam nas suas contas.')
        ->assertSee('1 conexão encerrada')
        ->assertDontSeeHtml("connection-{$closed->id}\"");

    expect($closed->fresh()->archived_at)->not->toBeNull()
        ->and($closed->fresh()->links()->count())->toBe(2)
        ->and(Transaction::query()->where('account_id', $this->account->id)->count())->toBe($imported)
        ->and($imported)->toBeGreaterThan(0);

    $component->call('archive', $other->id)
        ->assertDontSeeHtml('data-closed-connections')
        ->assertSeeHtml("connection-{$active->id}\"");
});

it('keeps a connection that still syncs on the list', function () {
    $active = BankConnection::factory()->for($this->user)->create();
    $failing = BankConnection::factory()->for($this->user)->create(['status' => ConnectionStatus::Failing]);

    $component = Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertDontSee('Remover da lista');

    foreach ([$active, $failing] as $connection) {
        $component->call('archive', $connection->id)
            ->assertSet('problem', 'Desconecte o banco antes de removê-lo da lista.');

        expect($connection->fresh()->archived_at)->toBeNull();
    }
});

it('shows the empty page once every connection left the list', function () {
    BankConnection::factory()->for($this->user)->create(['status' => ConnectionStatus::Disconnected])
        ->forceFill(['archived_at' => now()])->save();

    Livewire::actingAs($this->user)->test(BankConnections::class)
        ->assertSee('Nenhum banco conectado')
        ->assertDontSeeHtml('data-closed-connections');
});

it('does not take a connection of someone else off their list', function () {
    $other = BankConnection::factory()->create(['status' => ConnectionStatus::Disconnected]);

    Livewire::actingAs($this->user)->test(BankConnections::class)->call('archive', $other->id)->assertNotFound();

    expect($other->fresh()->archived_at)->toBeNull();
});
