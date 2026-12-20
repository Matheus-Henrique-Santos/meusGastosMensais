<?php

namespace App\Finance;

use DomainException;

/**
 * A rule of the ledger was broken. The field names the input that caused it, so a
 * form can show the message next to it; messages are user facing.
 */
final class InvalidEntry extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function nonPositiveAmount(): self
    {
        return new self('O valor precisa ser maior que zero.', 'amount');
    }

    public static function amountTooLarge(): self
    {
        return new self('O valor máximo por lançamento é R$ 999.999.999,99.', 'amount');
    }

    public static function unknownAccount(string $field = 'accountId'): self
    {
        return new self('Escolha uma das suas contas.', $field);
    }

    public static function archivedAccount(string $field = 'accountId'): self
    {
        return new self('Esta conta está arquivada. Reative-a para lançar nela.', $field);
    }

    public static function sameAccount(): self
    {
        return new self('Escolha uma conta de destino diferente da de origem.', 'toAccountId');
    }

    public static function missingDestination(): self
    {
        return new self('Escolha a conta de destino.', 'toAccountId');
    }

    public static function unknownCategory(): self
    {
        return new self('Escolha uma das suas categorias.', 'categoryId');
    }

    public static function categoryKindMismatch(string $expected): self
    {
        return new self("Escolha uma categoria de {$expected}.", 'categoryId');
    }

    public static function typeChange(): self
    {
        return new self('Uma transferência não vira receita ou despesa: exclua e lance de novo.', 'type');
    }

    public static function notACreditCard(): self
    {
        return new self('Parcelamento só existe em cartão de crédito com fechamento e vencimento definidos.', 'accountId');
    }

    public static function invalidInstallments(int $max): self
    {
        return new self("Escolha de 1 a {$max} parcelas, de pelo menos R$ 0,01 cada.", 'installments');
    }

    public static function installmentLocked(): self
    {
        return new self('Parcelas não são editadas uma a uma: estorne a compra e lance de novo.', 'amount');
    }

    public static function notAnInvoiceAccount(): self
    {
        return new self('Pague a fatura a partir de outra conta sua.', 'accountId');
    }

    public static function notACardPayment(): self
    {
        return new self('Só uma despesa inteira de uma conta, ou o pagamento de uma fatura, muda desse jeito.', 'cardId');
    }

    public static function notACard(): self
    {
        return new self('Escolha um cartão de crédito com fechamento e vencimento definidos.', 'cardId');
    }

    public static function movesOnlyBankAccounts(): self
    {
        return new self('Lançamentos de cartão não mudam de conta: eles pertencem às faturas dele.', 'toAccountId');
    }

    public static function unknownInvoice(): self
    {
        return new self('Escolha uma fatura do cartão de destino.', 'invoiceId');
    }

    public static function invoiceAlreadyPaid(): self
    {
        return new self('Esta fatura já está paga. Escolha outra fatura ou deixe o pagamento ir para a próxima.', 'invoiceId');
    }

    public static function refundAlwaysPaid(): self
    {
        return new self('Um estorno já foi devolvido pelo cartão e não fica pendente.', 'paid');
    }

    public static function refundLocked(): self
    {
        return new self('Um estorno não é editado: exclua-o e estorne a compra de novo.', 'amount');
    }
}
