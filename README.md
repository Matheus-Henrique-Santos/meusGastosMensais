# Meus Gastos

[![CI](https://github.com/Matheus-Henrique-Santos/meusGastosMensais/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Matheus-Henrique-Santos/meusGastosMensais/actions/workflows/ci.yml)

Aplicação de finanças pessoais: contas, cartões de crédito, lançamentos, importação de extratos e conexão com bancos, orçamento por categoria, metas, compartilhamento em família e API — para saber para onde vai cada real sem manter planilha.

As 14 entregas planejadas foram concluídas, cada um com critérios de aceite definidos antes do código, testes e CI verde.

<p align="center">
  <img src="docs/images/visao-geral.webp" alt="Visão geral com saldo, receitas, despesas, fluxo de caixa, gastos por categoria e evolução do saldo" width="49%">
  <img src="docs/images/importar-extrato.webp" alt="Conferência da importação de extrato antes de gravar, com lançamentos repetidos ignorados" width="49%">
</p>
<p align="center">
  <img src="docs/images/simulador-emprestimo.webp" alt="Simulador de empréstimo com tabela Price, parcelas, juros e renda comprometida" width="66%">
  <img src="docs/images/visao-geral-celular.webp" alt="Visão geral no celular" width="25%">
</p>
<p align="center"><sub>Telas reais do teste de ponta a ponta do CI, com dados fictícios.</sub></p>

## Funcionalidades

- **Visão geral** com saldo em contas (sem cartões), receitas, despesas e resultado do mês, fluxo de caixa dos últimos 6 meses, gastos por categoria (subcategorias somadas na principal, as maiores e "Outras"), evolução do saldo em 30 dias e o que vence nos próximos 7 dias — gráficos SVG gerados no servidor, com tabela equivalente para leitores de tela.
- **Contas** (corrente, poupança, carteira, cartão) com saldo inicial, saldo atual calculado e arquivamento.
- **Categorias** de receita e despesa com subcategorias; um conjunto padrão é criado no cadastro.
- **Lançamentos** do mês com navegação entre meses, filtros (conta, categoria com subcategorias, tipo, situação) e totais de receitas, despesas e resultado. Transferências entre contas são gravadas como um par e não contam como receita nem despesa; crédito no cartão também não é receita: o pagamento da fatura não entra em nenhum total e o estorno abate as despesas. No extrato do cartão, o pagamento vai para a fatura que devia exatamente aquele valor ou, sem ela, para a fechada mais antiga que ainda deve; os extratos podem ser importados em qualquer ordem, porque o pagamento que chegou antes das compras é revisto a cada importação. No extrato da conta corrente, a linha que pagou a fatura entra como transferência para o cartão (as compras já contam lá) quando o valor bate com o que um único cartão devia ou já recebeu; se o pagamento foi lançado antes, à mão ou pelo extrato do cartão, vira um só. Sem essa confirmação, fica como despesa, e em Editar dá para dizer que ela pagou a fatura de um cartão (ou desfazer, quando a importação se enganou).
- **Importação de extratos** OFX (SGML e XML, em UTF-8 ou Windows-1252) e CSV com escolha das colunas, prévia com os repetidos marcados e confirmação antes de gravar.
- **Cartão de crédito** com fechamento, vencimento e limite: compras à vista ou em até 48 parcelas caem na fatura certa, a fatura mostra total, pago, falta e situação (aberta, fechada, paga, vencida), o pagamento sai de outra conta e libera o limite, e o estorno cancela as parcelas ainda não faturadas e devolve as já faturadas como crédito na fatura aberta (para compras lançadas antes dessa regra, pergunta antes se o crédito já foi lançado à mão).
- **Regras de categorização** ("contém uber → Transporte", com conta e faixa de valor opcionais e prioridade), aplicadas na importação e sob demanda aos lançamentos sem categoria; dá para criar uma regra a partir de um lançamento.
- **Orçamentos mensais** por categoria (o da categoria inclui as subcategorias): planejado × gasto com barra de progresso, cópia do mês anterior e aviso no app e por e-mail ao chegar a 80% e ao passar de 100% — uma vez por limite.
- **Recorrências** (aluguel, salário, assinaturas) semanais, mensais ou anuais, com fim opcional: viram lançamentos pendentes 30 dias antes, por um comando agendado diário; dia 31 cai no último dia dos meses curtos e editar refaz só os pendentes daqui para frente.
- **Conexões bancárias** por agregador (padrão Open Finance): conectar, escolher qual conta sua recebe cada conta do banco e sincronizar sob demanda ou quando o banco avisa por webhook. Os lançamentos entram pelo mesmo importador dos extratos — sem duplicar e já categorizados pelas regras. Se o banco foi ligado à conta errada, ao trocar a conta o app oferece mover o que já tinha vindo, com as categorias e sem trazer de volta o que foi excluído. Vem com um Banco Demonstração que gera movimentos fictícios para testar o fluxo inteiro sem rede.
- **Metas de economia** com valor, prazo e quanto guardar por mês para chegar lá (o que falta dividido pelos meses restantes, arredondado para cima). A meta pode seguir o saldo de uma conta — cada transferência para a poupança já conta — ou receber aportes e retiradas registrados à mão.
- **Família** para quem divide as contas da casa: o responsável convida por e-mail como membro (vê e lança) ou somente leitura, e cada pessoa liga só as contas que quer mostrar. A conta compartilhada mostra saldo e lançamentos do mês com quem lançou cada um; o que um membro lança entra nos livros do dono da conta, com as categorias e orçamentos dele.
- **Simular empréstimo** antes de assinar: valor, prazo, juros ao mês, Price (parcelas iguais) ou SAC (decrescentes) e 1º vencimento dão o cronograma completo, o total pago e quanto da renda mensal a maior parcela leva — com alerta acima de 30%. A renda começa pela média das receitas recebidas nos últimos 3 meses completos (só os meses com receita; créditos no cartão não contam) e pode ser ajustada (somar a renda de quem divide as contas, por exemplo). Com o serviço motor-credito ligado (ver Decisões de projeto), mostra também IOF e CET. Nada é gravado.
- **API REST v1** para scripts, planilhas e outros apps: tokens pessoais em "Tokens de API" com permissões explícitas (`accounts:read`, `transactions:read`, `transactions:write`, `budgets:read`) e validade de 30, 90 ou 365 dias. Contas com saldo, categorias, lançamentos do mês com filtros e paginação, criação de lançamentos e orçamentos do mês — tudo em centavos e documentado em [`docs/openapi.json`](docs/openapi.json).

## Stack

| Camada | Escolha |
| --- | --- |
| Back-end | PHP 8.3+, Laravel 13 |
| Interface | Blade + Livewire, Tailwind CSS 4 (Vite) |
| Banco | PostgreSQL 16 |
| Qualidade | Pest 4, Larastan (nível 6), Pint |
| API | Laravel Sanctum (tokens pessoais com permissões), OpenAPI 3.1 |
| Infra | Docker (Apache + PHP 8.4, opcache), Docker Compose com PostgreSQL e Mailpit |
| CI | GitHub Actions: estilo, análise estática, testes em PHP 8.3 e 8.4 contra PostgreSQL, build do front-end, smoke test da stack Docker e testes de ponta a ponta com Playwright |

## Arquitetura

```mermaid
flowchart LR
    subgraph Entrada
        UI[Telas Livewire]
        API[API REST v1<br/>tokens Sanctum]
        IMP[Importação OFX/CSV]
        BANK[Agregador bancário<br/>webhook HMAC + job]
        REC[Recorrências<br/>comando agendado]
    end

    subgraph Domínio
        LEDGER[[Ledger<br/>único escritor]]
        POL{{Policies<br/>dono + família}}
        RULES[Regras de<br/>categorização]
        CYCLE[BillingCycle<br/>faturas]
    end

    subgraph Leitura
        BAL[AccountBalances]
        DASH[DashboardReport]
        BUD[BudgetReport]
        GOAL[GoalProgress]
    end

    UI --> POL
    API --> POL
    POL --> LEDGER
    IMP --> RULES --> LEDGER
    BANK --> IMP
    REC --> LEDGER
    LEDGER --> CYCLE
    LEDGER -- ExpensesRecorded<br/>após o commit --> ALERT[BudgetMonitor<br/>alertas 80% / 100%]
    LEDGER --> DB[(PostgreSQL)]
    DB --> BAL & DASH & BUD & GOAL
```

| Pasta | Papel |
| --- | --- |
| `app/Finance` | Regras de dinheiro: `Ledger` (toda escrita de lançamento), ciclo do cartão, recorrências, relatórios agregados (saldos, painel, orçamentos, metas) |
| `app/Import` | Parsers OFX/CSV e o importador com deduplicação |
| `app/Credit` | Simulação de empréstimo: cálculo local Price/SAC, adaptador do motor-credito e renda média |
| `app/Banking` | Contrato do agregador, driver de demonstração, sincronização e assinatura de webhook |
| `app/Households` | Família: convites, papéis, compartilhamento e resolução de acesso |
| `app/Livewire` | Telas: só validam a entrada e chamam o domínio |
| `app/Http/Controllers/Api/V1` | API: traduz HTTP para o mesmo domínio e as mesmas Policies das telas |
| `app/Policies` | Quem vê e altera o quê (dado de outra pessoa é sempre 404) |

## Decisões de projeto

- **Um único ponto de escrita.** `App\Finance\Ledger` grava os lançamentos: sinal do valor (entra positivo, sai negativo), categoria do tipo certo, contas do próprio usuário e as duas pontas da transferência numa transação de banco — se uma falha, nenhuma é gravada.
- **Dinheiro em centavos inteiros.** Nenhum valor monetário passa por `float`; formatação e parsing no padrão brasileiro ficam num value object.
- **Saldo derivado, não armazenado.** O saldo de uma conta é o saldo inicial mais os lançamentos pagos, somados numa única consulta agregada para todas as contas; não existe saldo "desencontrado" para corrigir. Lançamentos pendentes aparecem no mês, mas não mexem no saldo.
- **Importar duas vezes não duplica.** Cada linha do extrato ganha uma chave de importação — o FITID do banco ou, sem ele, um hash de data, valor, descrição normalizada e quantas vezes essa combinação já apareceu no arquivo — única por conta no banco de dados. Reimportar o mesmo arquivo ou um período sobreposto ignora o que já existe (inclusive em duas importações simultâneas), e duas compras idênticas no mesmo dia continuam sendo duas. A chave de um lançamento excluído fica guardada: ele não volta na próxima sincronização nem com outro extrato do mesmo período.
- **Fatura derivada, como o saldo.** A fatura guarda só a competência e as datas; total e pagamentos vêm dos lançamentos confirmados que apontam para ela, os mesmos que usam o limite e contam como despesa. O pendente (uma assinatura que o cartão ainda não cobrou) aparece à parte, como previsto, com um botão para confirmar. Compra no dia do fechamento vai para a fatura seguinte, dias além do fim do mês caem no último dia, e os centavos que não dividem igualmente ficam na 1ª parcela (R$ 100,00 em 3× = 33,34 + 33,33 + 33,33). A compra parcelada consome o limite inteiro na hora, como no banco. Um pagamento novo apontado para fatura fechada e já quitada é recusado (na tela e na API), e o mesmo formulário enviado duas vezes (clique duplo) grava um lançamento só, pela chave de envio única por pessoa; pagar a mais que o devido vira crédito levado para a fatura seguinte.
- **Regras previsíveis e que não atropelam o usuário.** A ordem de avaliação é explícita (prioridade, depois o texto mais específico, depois a regra mais antiga), uma regra de despesa nunca categoriza uma entrada, e só lançamentos sem categoria são tocados — o que a pessoa escolheu à mão fica.
- **Alertas que saem uma vez.** O Ledger dispara um evento só depois do commit; cada limite (80%, 100%) é reservado com um insert num índice único, então dois lançamentos simultâneos não geram aviso duplicado, e cruzar os dois de uma vez manda só o maior. Só despesa paga conta — conta pendente ainda não é dinheiro gasto.
- **Agendamento idempotente.** Cada recorrência guarda até onde já gerou e a próxima execução começa depois disso — rodar duas vezes não duplica e um lançamento apagado não volta, nem quando o valor ou a conta da recorrência mudam; um índice único (recorrência, data) segura duas execuções simultâneas. As datas são sempre calculadas a partir da primeira ocorrência, nunca da anterior, para o dia 31 não "escorregar" para o 28.
- **Agregador atrás de um contrato.** `App\Banking\BankAggregator` só lê (contas e movimentos); quem grava é o importador de extratos, então o id do lançamento no provedor (prefixado pelo provedor) vira a chave de importação. Cada sincronização relê alguns dias antes da última para pegar o que o banco publica atrasado, e a chave única torna essa sobreposição — e webhooks repetidos — inofensiva. Falha do provedor marca a conexão "com erro" sem gravar nada.
- **Leitura de OFX trocável.** `IMPORT_DRIVER=local` (padrão) lê o OFX aqui mesmo (`App\Import\OfxParser`); `extrato-api` manda o arquivo ao serviço de extratos (`POST /v1/imports` com chave `ex_…`, espera a fila em `GET /v1/imports/{id}` e lê as linhas em `GET /v1/transactions`), que trata OFX 1.x/2.x, latin-1/UTF-8, centavos exatos e recusa arquivo com mais de uma conta. Cada arquivo vai para um `account_ref` próprio (`mg-<conta>-<hash>`): quem decide o que é duplicado continua sendo o Meus Gastos, e uma prévia não confirmada não "gasta" lançamentos no serviço; a `Idempotency-Key` (`mg:<conta>:<sha256>`) faz prévia e confirmação usarem a mesma importação. Trocar de driver não duplica lançamentos: com FITID a chave de importação é a mesma nos dois leitores, e linhas sem FITID recebem de volta a descrição do leitor local (o serviço junta NAME e MEMO), casadas por data, valor e texto. As linhas são lidas pelo `account_ref` do arquivo (não pelo `import_id`, porque a reimportação após falha interna pode encontrar tudo como duplicado) e voltam na ordem do arquivo pelo `file_index` do serviço (0.7.0+), a mesma ordem do leitor local. Diferença consciente: o serviço recusa valor com fração de centavo (o leitor local arredonda); FITID repetido no arquivo com data ou valor diferentes também é recusado lá. A leitura inteira (envio, fila e listagem) tem um prazo só (`EXTRATO_API_WAIT_SECONDS`, padrão 15 s), bem abaixo do limite do PHP; uma falha interna do serviço (não do arquivo) gera uma nova importação com outra `Idempotency-Key`, no máximo uma por hora. Serviço fora do ar, lento ou recusando a chave (este caso vai ao log como erro): com `IMPORT_FALLBACK=true` (padrão) o arquivo é lido localmente; com `false`, a tela avisa que o serviço está indisponível. CSV continua sempre local, com as colunas escolhidas na tela.
- **Simulação de empréstimo trocável.** `CREDIT_DRIVER=local` (padrão) calcula aqui (`App\Credit\LocalLoanSimulator`) com as mesmas regras do serviço de crédito: aritmética decimal exata (bcmath), juros, prestação e amortização arredondados ao centavo meio-para-par, Price recalculado todo mês sobre o saldo e o prazo restantes (sem "balão" na última parcela), SAC com o resíduo na última, vencimentos contados do primeiro (31/01 → 28/02 → 31/03) e, com o 1º vencimento a mais de 30 dias, os juros dos dias extras na 1ª parcela — sem IOF e sem CET, e a tela avisa. `motor-credito` pede o cronograma ao serviço (`POST /v1/simulations` com chave `mc_…`, IOF financiado), que devolve também IOF, valor financiado, valor liberado e CET mensal e anual. Um teste do grupo `credito-live`, rodado pelo CI do serviço contra ele de verdade, confere que os dois drivers dão as mesmas parcelas centavo a centavo (Price, SAC, taxa zero, 420 meses, carência). Recusa do serviço (422) aparece no campo certo do formulário; serviço fora do ar, lento ou recusando a chave (este caso vai ao log como erro): com `CREDIT_FALLBACK=true` (padrão) o cálculo é feito aqui, com aviso; com `false`, a tela diz que o serviço não respondeu.
- **Avisos atrás de um canal trocável.** Alertas de orçamento e convites da família escolhem o canal em `App\Notifications\AlertRouting`: `ALERTS_DRIVER=mail` (padrão) envia por e-mail como sempre; `notifica-api` entrega pelo serviço de notificações (`POST /v1/messages`, chave `nt_…`, `Idempotency-Key` = `dedupe_key`, novas tentativas em 5xx e falha de conexão; 408/429 voltam à fila pelo tempo do `Retry-After`, limitado a 1 hora; os demais 4xx falham de vez, sem repetir, e o erro registrado não leva destinatário nem corpo da resposta), por WhatsApp para quem escolheu isso em **Avisos** e tem celular cadastrado, por e-mail para os demais. O alerta continua saindo uma vez por limiar (a trava é do banco, antes de qualquer canal). Sem o serviço, nada muda.
- **Webhook autenticado e barato.** O corpo bruto é assinado com HMAC-SHA256 junto do timestamp (`X-Timestamp`, `X-Signature`); assinatura errada, de outro corpo ou com mais de 5 minutos é recusada com 401, e provedor sem segredo configurado tem todos os webhooks recusados. Validado, o webhook só enfileira um job único por conexão e responde 202 — inclusive para conexões desconhecidas, para não revelar quais existem.
- **Painel em número fixo de consultas.** Todos os números da visão geral saem de 8 consultas agregadas, com 10 ou 10 mil lançamentos (há teste contando as queries). A evolução do saldo é reconstruída de trás para frente a partir do saldo de hoje e das somas diárias, sem guardar histórico.
- **Dados por usuário, sempre.** Todo registro pertence a um usuário e é acessado via Policy; tentar abrir o dado de outra pessoa responde 404.
- **Compartilhar sem abrir as portas.** A família enxerga uma conta só pelas habilidades próprias (`viewShared`, `record`, `deleteShared`); as telas do dono (cartão, importação, conexões) continuam exclusivas dele. O vínculo é lido a cada verificação, então remover alguém ou sair corta o acesso na próxima requisição e desfaz o compartilhamento das contas de quem saiu. O convite guarda só o hash SHA-256 do token, vale 7 dias, uma vez e apenas para o e-mail convidado, e é aceito por POST — a prévia do link no cliente de e-mail não aceita por ninguém.
- **API com as mesmas regras do app.** Os controllers só traduzem HTTP: lançamentos criados pela API passam pelo `Ledger` e o acesso pelas mesmas Policies (dado de outra pessoa é 404, leitor da família recebe 403). Sessão do navegador nunca autentica a API (`sanctum.guard` vazio); o segredo do token é mostrado uma vez, guardado como hash e tem prefixo `mg_` para scanners de segredo; limite de 60 requisições por minuto por token. Um teste compara as rotas `/api/v1` com o `openapi.json` (caminho, método e permissão exigida), então a documentação não fica para trás.
- **Datas no fuso de quem usa.** Lançamentos são datas de calendário no Brasil; "hoje" e "este mês" seguem `America/Sao_Paulo`.
- **Eloquent estrito fora de produção.** Lazy loading, atributos inexistentes e campos descartados em silêncio quebram o teste em vez de virarem bug em produção.
- **Senha esquecida sem pistas.** "Esqueci minha senha" responde o mesmo para um e-mail sem conta, e a busca fica na fila, para o tempo de resposta também não contar. O link vale 60 minutos, funciona uma vez e vai criptografado na fila. Senha nova (pelo link ou em `/perfil/senha`, que pede a atual) desconecta os outros aparelhos e gera um aviso por e-mail; os tokens de API continuam valendo e são revogados um a um. Na stack local, o login `Matheus` volta à senha `123` sempre que o app reinicia.
- **Autenticação própria e enxuta.** Cadastro e login com Form Requests, senha com letras e números (máx. 72 bytes, limite do bcrypt), sessão regenerada no login e invalidada no logout, bloqueio por e-mail + IP após 5 tentativas e limite de cadastros por visitante.

## Rodar localmente

Só precisa do Docker. Um comando sobe tudo (app, fila, agendador, PostgreSQL e Mailpit), aplica as migrations, cria os dados de exemplo e espera o app responder.

**Windows** — Docker Desktop com o backend WSL2 ligado. No PowerShell, dentro da pasta do projeto:

```powershell
git clone https://github.com/Matheus-Henrique-Santos/meusGastosMensais.git meus-gastos
cd meus-gastos
powershell -ExecutionPolicy Bypass -File .\dev.ps1
```

Funciona no Windows PowerShell 5.1 (o que vem no Windows 10/11) e no PowerShell 7.x — o CI roda o script e os testes dele nas duas versões num Windows de verdade (workflow `dev.ps1 no Windows`). `.\dev.ps1 Help` lista os comandos; sem o Docker Desktop instalado ou aberto, o script para com uma mensagem dizendo o que fazer. Nos exemplos com `curl`, use `curl.exe` no PowerShell: lá `curl` é apelido do `Invoke-WebRequest` e aceita outros parâmetros.

**WSL / Linux** — Docker Desktop com a integração WSL ligada para a sua distribuição (ou Docker Engine):

```bash
git clone https://github.com/Matheus-Henrique-Santos/meusGastosMensais.git meus-gastos
cd meus-gastos
./dev.sh
```

| O quê | Onde |
|---|---|
| App | <http://localhost:8020> |
| Login | **`Matheus`** / **`123`** (ou `demo@meusgastos.test` / `password`) |
| E-mails (alertas de orçamento, convites da família) | <http://localhost:8045> (Mailpit) |
| Parar | `./dev.sh down` ou `.\dev.ps1 -Acao Down` (o banco é mantido) |

Outros comandos: `./dev.sh status` (containers e se o app responde), `./dev.sh logs [serviço]`, `./dev.sh reset` (apaga o banco e recria os dados de exemplo; pede confirmação). No Windows: `.\dev.ps1 -Acao Status`, `-Acao Logs [-Servico queue]` e `-Acao Reset [-Sim]`. No WSL, mantenha o projeto dentro do Linux (ex.: `~/projetos`), não em `/mnt/c` — o script avisa, porque o Docker fica bem mais lento lá.

Cada projeto do portfólio tem portas próprias, para rodarem juntos na mesma máquina: Super Gestão 8010 (e-mails 8035), Meus Gastos 8020 (8045), Torque 8030 (8055) e controlador_agendas 8040/8041 (8065). Para mudar, edite `APP_PORT` e `MAILPIT_PORT` no `.env`; os scripts avisam se a porta já estiver em uso. As portas ficam presas a `127.0.0.1` e o PostgreSQL não é publicado.

- Os dois logins já têm contas, um cartão e um mês de lançamentos.
- O login de desenvolvimento só é criado com `APP_ENV=local` (ou `DEV_SEED_USER=true`) e nunca em produção; o cadastro continua exigindo senha forte.
- A mesma imagem roda o app (que aplica as migrations), a fila (`queue:work`) e o agendador (`schedule:work`, que gera as recorrências), escolhidos por `CONTAINER_ROLE`. Sem os scripts: `docker compose up -d --build --wait`.

Para usar a API, crie um token em **Tokens de API** (ou pela linha de comando: `docker compose exec app php artisan api:token demo@meusgastos.test --ability=accounts:read --days=30`) e chame, por exemplo:

```bash
curl -H "Authorization: Bearer <token>" http://localhost:8020/api/v1/accounts
```

A especificação completa está em [`docs/openapi.json`](docs/openapi.json) (abre em qualquer visualizador OpenAPI, como o Swagger Editor).

### Ligar os serviços opcionais

Avisos, leitura de OFX e simulador funcionam sozinhos. Para usar os serviços do portfólio que estiverem no ar, escolha o driver e a chave no `.env` e rode `./dev.sh` (ou `.\dev.ps1`) de novo:

```dotenv
ALERTS_DRIVER=notifica-api      # NOTIFICA_API_KEY=nt_...
IMPORT_DRIVER=extrato-api       # EXTRATO_API_KEY=ex_...
CREDIT_DRIVER=motor-credito     # MOTOR_CREDITO_API_KEY=...
```

Dentro do container, `localhost` é o próprio container. Por isso o endereço padrão no Docker é `http://host.docker.internal:<porta>`, que no Docker Desktop alcança os serviços da sua máquina; se o seu `.env` é antigo e ainda tem as linhas `*_URL=http://localhost:...`, apague-as. Com o Docker instalado direto no Linux ou no WSL, serviços presos a `127.0.0.1` não são alcançáveis por esse nome: ponha os dois projetos na mesma rede, como em `compose.eco.yaml`.

### Validar no seu PC

Um comando sobe a stack (se ainda não estiver no ar) e percorre, num Chromium de verdade, os mesmos fluxos do e2e do CI com o login **Matheus / 123**: login (senha errada e certa), senha esquecida e trocada (com o outro navegador desconectado), conta nova, despesa, transferência e receita com o saldo conferido, importação OFX (a 2ª vez reconhece os repetidos), orçamento, cobrança pendente confirmada na fatura do cartão (também no celular), despesa marcada e desmarcada como pagamento de fatura, pagamento da fatura no extrato do banco entrando como transferência para o cartão (também no celular), banco religado a outra conta com os lançamentos movidos, as demais telas, token de API criado na tela e as permissões dele, uso no celular e o simulador de empréstimo (inclusive só com o teclado).

```bash
./dev.sh validate          # WSL / Linux
./dev.sh validate video    # grava um vídeo por fluxo, para assistir depois
```

```powershell
.\dev.ps1 Validate         # Windows (PowerShell 5.1 ou 7)
.\dev.ps1 Validate Video
```

O modo `video` roda os mesmos fluxos mais devagar, com uma pausa em cada tela importante, sem abrir janela nem usar o mouse, e deixa em `validacao/<data>/videos/index.html` os vídeos em ordem (`01-login-recusado.webm`…). Ele não tira prints nem confere acessibilidade; isso fica para a validação normal.

Precisa, além do Docker, do **Node.js 20+** (Windows: `winget install OpenJS.NodeJS.LTS`; WSL: `nvm install --lts`). Na primeira vez o script instala as dependências de `e2e/` e baixa o Chromium do Playwright (~150 MB, alguns minutos); depois a validação leva cerca de um minuto. No WSL, se o Chromium reclamar de biblioteca do sistema: `cd e2e && sudo npx playwright install-deps chromium`, uma vez.

Ao final aparece o resumo e onde está o resultado, numa pasta nova por execução (fora do Git):

```text
Validação: 16/16 fluxos ok · 2 pulados (pedem o notifica-api)
Relatório: validacao/2026-12-17_2110/relatorio/index.html
Prints:    validacao/2026-12-17_2110/screenshots
```

| Em `validacao/<data>/` | O que é |
|---|---|
| `relatorio/index.html` | relatório do Playwright: cada fluxo, passo a passo, com tempo e erro; abra no navegador |
| `screenshots/` | um print de cada tela importante, numerados na ordem do fluxo (`03-dashboard.png`, `08-import-preview.png`, `18-mobile-dashboard.png`, …) |
| `falhas/` | só quando algo falha: print da tela no momento do erro e o *trace* (`npx playwright show-trace <arquivo>.zip`, dentro de `e2e/`) |
| `resultado.json` | o mesmo resultado em JSON |

O código de saída é 0 quando tudo passou e diferente de 0 quando algum fluxo falhou (`FALHOU` com o nome do fluxo) ou não rodou por vir depois de uma falha. A validação cria uma conta, lançamentos e um token novos a cada execução e pode rodar quantas vezes quiser no mesmo banco; para voltar ao zero, `./dev.sh reset -y`. Os 2 fluxos pulados são os do notifica-api, que rodam no job **Ecosystem e2e** do CI.

### Sem Docker

Requisitos: PHP 8.3+, Composer, Node 22+ e PostgreSQL.

```bash
git clone https://github.com/Matheus-Henrique-Santos/meusGastosMensais.git meus-gastos
cd meus-gastos
cp .env.example .env            # ajuste DB_* para o seu PostgreSQL
composer setup                  # instala dependências, gera a chave, migra e compila o front-end
php artisan db:seed             # opcional: Matheus / 123 e demo@meusgastos.test / password
composer dev                    # servidor + Vite em http://localhost:8000
```

Fora do Docker, rode também `php artisan queue:work` (alertas, convites e sincronização bancária) e `php artisan schedule:work` (recorrências geradas todo dia).

## Qualidade

```bash
composer test         # Pest
composer analyse      # Larastan nível 6
composer lint:check   # Pint
```

Os testes rodam contra PostgreSQL (o banco de `meus_gastos_test`, configurado no `phpunit.xml`), porque parte das regras mora no banco — CHECKs e índices únicos que seguram duplicidade e concorrência. No CI, o mesmo conjunto roda em PHP 8.3 e 8.4, e um job sobe a stack Docker e testa o app e a API de ponta a ponta.

Os fluxos principais também rodam no navegador com Playwright (pasta `e2e/`) contra a stack Docker: login como Matheus, conta nova, despesa/transferência/receita com saldo conferido, importação OFX (2ª vez reconhece os repetidos), orçamento, token de API criado na tela e usado na API, e as telas no celular. O CI roda o próprio `validate`, duas vezes no mesmo banco (pelo `dev.sh` e pelo `dev.ps1`); veja [Validar no seu PC](#validar-no-seu-pc).

Um segundo job (**Ecosystem e2e**) liga o app ao [notifica-api](https://github.com/Matheus-Henrique-Santos/notifica-api) de verdade, construído do código-fonte: `ALERTS_DRIVER=notifica-api`, rede Docker `eco` (`compose.eco.yaml`) e os templates `budget_alert` e `household_invitation` registrados pela API antes de subir o app. Ele roda os fluxos principais e depois `e2e/tests/services.spec.ts` (`ECO=1`): um orçamento estourado vira mensagem no serviço e chega ao Mailpit **do notifica-api** (e não ao do app), e reenviar o mesmo aviso — como faria uma nova tentativa da fila, com a mesma `Idempotency-Key` — devolve a mensagem original (200) já `sent`, sem um segundo e-mail. Para repetir na sua máquina, siga os comandos do topo de `compose.eco.yaml`.

## Licença

MIT
