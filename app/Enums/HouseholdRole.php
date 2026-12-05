<?php

namespace App\Enums;

enum HouseholdRole: string
{
    case Owner = 'owner';
    case Member = 'member';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Responsável',
            self::Member => 'Membro',
            self::Viewer => 'Somente leitura',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Convida, remove pessoas e encerra a família.',
            self::Member => 'Vê as contas compartilhadas e lança receitas e despesas nelas.',
            self::Viewer => 'Vê as contas compartilhadas, sem alterar nada.',
        };
    }

    /**
     * Whether this role may record income and expenses in accounts shared with the household.
     */
    public function canRecord(): bool
    {
        return $this !== self::Viewer;
    }

    /**
     * Roles an invitation can grant: there is a single owner, the one who created the household.
     *
     * @return list<self>
     */
    public static function invitable(): array
    {
        return [self::Member, self::Viewer];
    }
}
