<?php

namespace App\Credit;

/**
 * Builds the repayment schedule of a loan: LocalLoanSimulator (default) or
 * MotorCreditoLoanSimulator (CREDIT_DRIVER=motor-credito), chosen in AppServiceProvider.
 */
interface LoanSimulator
{
    /**
     * @throws InvalidLoan when the service refuses the input (per field)
     * @throws CreditUnavailable when the service does not answer and there is no fallback
     */
    public function simulate(LoanRequest $request): LoanSimulation;
}
