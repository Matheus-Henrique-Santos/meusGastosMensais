<?php

namespace App\Console\Commands;

use App\Api\IssueApiToken;
use App\Enums\ApiAbility;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Creates an API token from the command line, for provisioning scripts and the Docker
 * smoke test. Same rules as /perfil/tokens: explicit abilities, fixed expiry options.
 */
class IssueApiTokenCommand extends Command
{
    protected $signature = 'api:token
        {email : E-mail of the account owner}
        {--ability=* : Ability to grant (repeat for more): accounts:read, transactions:read, transactions:write, budgets:read}
        {--name=CLI : How the token is listed in /perfil/tokens}
        {--days= : Expire after 30, 90 or 365 days (default: never)}
        {--plain : Print only the token}';

    protected $description = 'Create a personal API token';

    public function handle(IssueApiToken $issue): int
    {
        $input = [
            'abilities' => $this->option('ability'),
            'name' => $this->option('name'),
            'days' => $this->option('days'),
        ];

        $validator = Validator::make($input, [
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', 'distinct', Rule::enum(ApiAbility::class)],
            'name' => ['required', 'string', 'max:60'],
            'days' => ['nullable', 'integer', Rule::in(IssueApiToken::EXPIRY_DAYS)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::INVALID;
        }

        $user = User::query()->where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error('Nenhuma conta com esse e-mail.');

            return self::FAILURE;
        }

        /** @var list<string> $values */
        $values = $input['abilities'];
        /** @var string $name */
        $name = $input['name'];

        $token = $issue->handle(
            $user,
            $name,
            array_map(fn (string $value): ApiAbility => ApiAbility::from($value), $values),
            is_numeric($input['days']) ? (int) $input['days'] : null,
        );

        if (! $this->option('plain')) {
            $this->info("Token \"{$token->accessToken->name}\" criado para {$user->email}. Guarde-o: ele não será exibido de novo.");
        }

        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
