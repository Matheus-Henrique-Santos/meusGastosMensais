<?php

/*
 * Only the messages that cannot be customised per form request live here: the
 * Password rule object reads them from the translator. Everything else is worded
 * in each request's messages(), next to the rules it explains.
 */
return [
    'password' => [
        'letters' => 'A :attribute precisa ter pelo menos uma letra.',
        'mixed' => 'A :attribute precisa ter letras maiúsculas e minúsculas.',
        'numbers' => 'A :attribute precisa ter pelo menos um número.',
        'symbols' => 'A :attribute precisa ter pelo menos um símbolo.',
        'uncompromised' => 'Esta :attribute apareceu num vazamento de dados. Escolha outra.',
    ],
];
