<?php

namespace App\Households;

use DomainException;

/**
 * A household action that cannot happen; the message is meant for the person.
 */
final class HouseholdError extends DomainException
{
    public static function alreadyInHousehold(): self
    {
        return new self('Você já faz parte de uma família. Saia dela antes de criar ou entrar em outra.');
    }

    public static function onlyOwner(): self
    {
        return new self('Só o responsável pela família pode fazer isso.');
    }

    public static function alreadyMember(): self
    {
        return new self('Essa pessoa já faz parte da família.');
    }

    public static function ownerCannotLeave(): self
    {
        return new self('O responsável não sai da família: encerre-a para desfazer o compartilhamento.');
    }

    public static function invalidInvitation(): self
    {
        return new self('Este convite não vale mais: ele expirou, já foi usado ou foi cancelado. Peça um novo.');
    }

    public static function wrongRecipient(): self
    {
        return new self('Este convite foi enviado para outro e-mail. Entre com a conta desse e-mail para aceitá-lo.');
    }

    public static function notYourAccount(): self
    {
        return new self('Só quem é dono da conta decide se ela é compartilhada.');
    }

    public static function notInHousehold(): self
    {
        return new self('Crie uma família ou aceite um convite antes de compartilhar contas.');
    }
}
