<?php

namespace App\Exceptions;

use DomainException;

/**
 * Messages are user facing: the editor shows them as validation errors.
 */
final class InvalidCategoryTree extends DomainException
{
    public static function foreignParent(): self
    {
        return new self('Categoria principal não encontrada.');
    }

    public static function ownParent(): self
    {
        return new self('Uma categoria não pode ficar dentro dela mesma.');
    }

    public static function tooDeep(): self
    {
        return new self('Subcategorias só podem ficar dentro de uma categoria principal.');
    }

    public static function parentWithChildren(): self
    {
        return new self('Esta categoria tem subcategorias e não pode virar subcategoria.');
    }

    public static function kindChangeWithChildren(): self
    {
        return new self('Mova ou exclua as subcategorias antes de trocar o tipo desta categoria.');
    }
}
