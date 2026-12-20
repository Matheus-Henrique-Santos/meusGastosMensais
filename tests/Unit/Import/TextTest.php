<?php

use App\Import\Text;

it('tells an invoice payment from a purchase given back', function (string $description, bool $payment) {
    expect(Text::isInvoicePayment($description))->toBe($payment);
})->with([
    ['PAGAMENTO RECEBIDO', true],
    ['Pagto. débito em conta', true],
    ['PGTO FATURA', true],
    ['PAG BOLETO', true],
    ['PAGAMENTOS RECEBIDOS', true],
    ['DEBITO AUTOMATICO', true],
    ['Fatura paga', true],
    ['PAG*LOJA DO ZE', false],
    ['PAG *LOJA DO ZE', false],
    ['PAGSEGURO LOJA', false],
    ['EST PAGTO DUPLICADO', false],
    ['Estorno de pagamento', false],
    ['Devolução Loja X', false],
]);

it('reads the description of a card payment in a bank account only as a hint', function (string $description, bool $mentions) {
    expect(Text::mentionsCardPayment($description))->toBe($mentions);
})->with([
    ['PAGTO FATURA CARTAO', true],
    ['Pagamento cartão de crédito', true],
    ['DEB AUT 1234', true],
    ['COMPRA CARTAO DEBITO PADARIA', false],
    ['CARTAO DEBITO MERCADO', false],
    ['PAGTO CARTAO DEBITO AUTOMATICO', true],
    ['ANUIDADE CARTAO', false],
    ['PIX JOAO', false],
]);

it('keeps only the words that tell one card from another', function () {
    expect(Text::words('Cartão de Crédito Nubank'))->toBe(['nubank'])
        ->and(Text::words('Cartão Banco do Brasil'))->toBe([])
        ->and(Text::words('PGTO FATURA ITAÚ C6 *8841'))->toBe(['itau', 'c6', '8841']);
});
