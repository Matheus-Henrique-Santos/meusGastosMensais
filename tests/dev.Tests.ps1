# Testes do dev.ps1 (Pester 5). Carrega só as funções testadas pelo AST,
# sem executar o script (que subiria a stack).
BeforeAll {
    $erros = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile(
        (Join-Path $PSScriptRoot '..' 'dev.ps1'), [ref]$null, [ref]$erros)
    foreach ($nome in 'Invoke-Sondagem', 'Get-ValidateArguments') {
        $funcao = $ast.Find({
                param($no)
                $no -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $no.Name -eq $nome
            }.GetNewClosure(), $true)
        if (-not $funcao) { throw "Função $nome não encontrada no dev.ps1" }
        . ([scriptblock]::Create($funcao.Extent.Text))
    }
}

Describe 'Invoke-Sondagem' {
    BeforeEach { $ErrorActionPreference = 'Stop' }

    It 'comando inexistente devolve Ok falso, sem exceção' {
        { $script:r = Invoke-Sondagem { comando-que-nao-existe-xyz --versao } } | Should -Not -Throw
        $script:r.Ok | Should -BeFalse
    }

    It 'comando nativo que escreve no stderr e sai com erro devolve Ok falso, sem exceção' {
        { $script:r = Invoke-Sondagem { sh -c 'echo falhou >&2; exit 3' } } | Should -Not -Throw
        $script:r.Ok | Should -BeFalse
    }

    It 'comando nativo com sucesso devolve Ok verdadeiro e a saída' {
        $r = Invoke-Sondagem { sh -c 'echo aviso >&2; echo pronto' }
        $r.Ok | Should -BeTrue
        $r.Saida | Should -Be 'pronto'
    }
}

Describe 'Get-ValidateArguments' {
    It 'passa a URL da porta em uso para o validate.mjs' {
        $argumentos = Get-ValidateArguments 'http://localhost:9123'
        $argumentos | Should -Be @('e2e/validate.mjs', '--base-url', 'http://localhost:9123')
    }

    It 'grava video so quando pedido' {
        (Get-ValidateArguments 'http://x' $true) -join ' ' | Should -Be 'e2e/validate.mjs --base-url http://x --video'
        (Get-ValidateArguments 'http://x') -join ' ' | Should -Be 'e2e/validate.mjs --base-url http://x'
    }
}
