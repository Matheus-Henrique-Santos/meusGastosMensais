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
