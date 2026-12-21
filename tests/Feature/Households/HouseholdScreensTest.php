<?php

use App\Enums\CategoryKind;
use App\Enums\HouseholdRole;
use App\Households\Households;
use App\Livewire\Households\HouseholdManager;
use App\Livewire\Households\SharedAccount;
use App\Models\Account;
use App\Models\Category;
use App\Models\HouseholdInvitation;
use App\Models\HouseholdMember;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\HouseholdInvitationSent;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
    Notification::fake();
    $this->households = app(Households::class);
    $this->owner = User::factory()->create(['name' => 'Ana', 'email' => 'ana@example.com']);
    $this->member = User::factory()->create(['name' => 'Bruno', 'email' => 'bruno@example.com']);
});

function joinAs(User $owner, User $user, HouseholdRole $role): void
{
    $households = app(Households::class);
    $households->accept($user, $households->invite($owner, $user->email, $role));
}

it('sends guests to the login page', function () {
    $this->get(route('households.index'))->assertRedirect(route('login'));
    $this->get(route('invitations.show', 'qualquer'))->assertRedirect(route('login'));
});

it('creates a household and invites someone by e-mail', function () {
    $this->actingAs($this->owner)->get(route('households.index'))->assertOk()->assertSee('Crie sua família');

    Livewire::actingAs($this->owner)->test(HouseholdManager::class)
        ->set('name', 'Casa da Ana')
        ->call('createHousehold')
        ->assertSet('notice', 'Família Casa da Ana criada. Convide quem vai compartilhar as contas com você.')
        ->set('inviteEmail', 'ana@example.com')
        ->call('invite')
        ->assertHasErrors('inviteEmail')
        ->set('inviteEmail', 'bruno@example.com')
        ->set('inviteRole', 'owner')
        ->call('invite')
        ->assertHasErrors('inviteRole')
        ->set('inviteRole', 'viewer')
        ->call('invite')
        ->assertHasNoErrors()
        ->assertSee('bruno@example.com · somente leitura · até 22/12');

    Notification::assertSentTo(new AnonymousNotifiable, HouseholdInvitationSent::class, function (HouseholdInvitationSent $sent) {
        $mail = $sent->toMail(new AnonymousNotifiable);

        return $mail->actionUrl === route('invitations.show', $sent->token)
            && $mail->subject === 'Ana convidou você para a família Casa da Ana';
    });
});

it('accepts an invitation from the e-mail link with a POST', function () {
    $this->households->create($this->owner, 'Casa da Ana');
    $token = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);

    $this->actingAs($this->member)->get(route('invitations.show', $token))
        ->assertOk()
        ->assertSee('Família Casa da Ana')
        ->assertSee('Ana convidou você como')
        ->assertSee('Aceitar convite');

    expect(HouseholdMember::query()->where('user_id', $this->member->id)->exists())->toBeFalse();

    $this->actingAs($this->member)->post(route('invitations.accept', $token))
        ->assertRedirect(route('households.index'))
        ->assertSessionHas('status', 'Bem-vindo à família Casa da Ana!');

    $this->actingAs($this->member)->get(route('invitations.show', $token))->assertOk()->assertSee('Convite indisponível');
    $this->actingAs($this->member)->post(route('invitations.accept', $token))
        ->assertRedirect(route('invitations.show', $token))
        ->assertSessionHas('error');
});

it('brings someone without an account back to the invitation after signing up', function () {
    $this->households->create($this->owner, 'Casa da Ana');
    $token = $this->households->invite($this->owner, 'carla@example.com', HouseholdRole::Member);

    $this->get(route('invitations.show', $token))->assertRedirect(route('login'));

    $this->post(route('register.store'), [
        'name' => 'Carla Dias',
        'email' => 'carla@example.com',
        'password' => 'senha-forte-123',
        'password_confirmation' => 'senha-forte-123',
    ])->assertSessionHasNoErrors()->assertRedirect(route('invitations.show', $token));

    $this->get(route('invitations.show', $token))->assertOk()->assertSee('Aceitar convite');
});

it('tells who opened someone else\'s invitation to log in with the right account', function () {
    $this->households->create($this->owner, 'Casa da Ana');
    $token = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);
    $other = User::factory()->create();

    $this->actingAs($other)->get(route('invitations.show', $token))
        ->assertOk()
        ->assertSee('Este convite foi enviado para bruno@example.com')
        ->assertDontSee('Aceitar convite');

    expect(HouseholdInvitation::query()->sole()->accepted_at)->toBeNull();
});

it('shares an account with a switch and shows it to the household with its balance', function () {
    $this->households->create($this->owner, 'Casa');
    joinAs($this->owner, $this->member, HouseholdRole::Member);
    $account = Account::factory()->for($this->owner)->create(['name' => 'Conta da casa', 'opening_balance' => Money::parse('500,00')]);

    Livewire::actingAs($this->member)->test(HouseholdManager::class)->assertSee('Ninguém compartilhou contas com você ainda.');

    Livewire::actingAs($this->owner)->test(HouseholdManager::class)
        ->call('toggleShare', $account->id)
        ->assertSet('notice', 'Conta da casa agora é vista pela família.');

    Livewire::actingAs($this->member)->test(HouseholdManager::class)
        ->assertSee('Conta da casa')
        ->assertSee('de Ana')
        ->assertSee('R$ 500,00');

    Livewire::actingAs($this->member)->test(HouseholdManager::class)
        ->call('toggleShare', $account->id)
        ->assertNotFound();
});

it('lets a member record in a shared account with the owner\'s categories', function () {
    $this->households->create($this->owner, 'Casa');
    joinAs($this->owner, $this->member, HouseholdRole::Member);
    $account = Account::factory()->for($this->owner)->create(['opening_balance' => Money::parse('500,00')]);
    $this->households->share($this->owner, $account, true);
    $groceries = Category::factory()->for($this->owner)->create(['name' => 'Mercado', 'kind' => CategoryKind::Expense]);
    $foreign = Category::factory()->for($this->member)->create(['kind' => CategoryKind::Expense]);

    $this->actingAs($this->member)->get(route('households.account', $account->id))->assertOk()->assertSee('Novo lançamento');

    Livewire::actingAs($this->member)->test(SharedAccount::class, ['accountId' => $account->id])
        ->assertSee('Mercado')
        ->set('description', 'Feira')
        ->set('amount', '80,00')
        ->set('categoryId', (string) $foreign->id)
        ->call('record')
        ->assertHasErrors('categoryId')
        ->set('categoryId', (string) $groceries->id)
        ->call('record')
        ->assertHasNoErrors()
        ->assertSet('notice', "Lançado em {$account->name}: Feira.")
        ->assertSee('por Bruno')
        ->assertSee('R$ 420,00');

    $transaction = Transaction::query()->sole();
    expect([$transaction->user_id, $transaction->created_by, $transaction->category_id, $transaction->amount->cents])
        ->toBe([$this->owner->id, $this->member->id, $groceries->id, -8000]);
});

it('shows a shared account read-only to viewers', function () {
    $this->households->create($this->owner, 'Casa');
    joinAs($this->owner, $this->member, HouseholdRole::Viewer);
    $account = Account::factory()->for($this->owner)->create();
    $this->households->share($this->owner, $account, true);

    $this->actingAs($this->member)->get(route('households.account', $account->id))->assertOk()->assertDontSee('Novo lançamento');

    Livewire::actingAs($this->member)->test(SharedAccount::class, ['accountId' => $account->id])
        ->set('description', 'Feira')
        ->set('amount', '80,00')
        ->call('record')
        ->assertForbidden();

    expect(Transaction::query()->count())->toBe(0);
});

it('answers 404 for private accounts and right after someone is removed', function () {
    $this->households->create($this->owner, 'Casa');
    joinAs($this->owner, $this->member, HouseholdRole::Member);
    $private = Account::factory()->for($this->owner)->create();
    $shared = Account::factory()->for($this->owner)->create();
    $this->households->share($this->owner, $shared, true);

    $this->actingAs($this->member)->get(route('households.account', $private->id))->assertNotFound();
    $this->actingAs($this->member)->get(route('households.account', $shared->id))->assertOk();

    $this->households->remove($this->owner, HouseholdMember::query()->where('user_id', $this->member->id)->sole()->id);

    $this->actingAs($this->member)->get(route('households.account', $shared->id))->assertNotFound();
});

it('lets the member delete their own entry but not the owner\'s', function () {
    $this->households->create($this->owner, 'Casa');
    joinAs($this->owner, $this->member, HouseholdRole::Member);
    $account = Account::factory()->for($this->owner)->create();
    $this->households->share($this->owner, $account, true);

    $component = Livewire::actingAs($this->member)->test(SharedAccount::class, ['accountId' => $account->id])
        ->set('description', 'Padaria')
        ->set('amount', '12,00')
        ->call('record');
    $mine = Transaction::query()->sole();

    Livewire::actingAs($this->owner)->test(SharedAccount::class, ['accountId' => $account->id])
        ->set('description', 'Luz')
        ->set('amount', '200,00')
        ->call('record');
    $theirs = Transaction::query()->where('description', 'Luz')->sole();

    Livewire::actingAs($this->member)->test(SharedAccount::class, ['accountId' => $account->id])
        ->call('delete', $theirs->id)
        ->assertForbidden();

    $component->call('delete', $mine->id)->assertSet('notice', 'Lançamento excluído: Padaria.');

    expect(Transaction::query()->pluck('description')->all())->toBe(['Luz']);
});

it('lets the member leave, which takes their access away', function () {
    $this->households->create($this->owner, 'Casa');
    joinAs($this->owner, $this->member, HouseholdRole::Member);
    $shared = Account::factory()->for($this->owner)->create();
    $this->households->share($this->owner, $shared, true);

    Livewire::actingAs($this->member)->test(HouseholdManager::class)
        ->assertSee('Sair da família')
        ->call('leave')
        ->assertSet('notice', 'Você saiu da família. Suas contas voltaram a ser só suas.')
        ->assertSee('Crie sua família');

    $this->actingAs($this->member)->get(route('households.account', $shared->id))->assertNotFound();
});
