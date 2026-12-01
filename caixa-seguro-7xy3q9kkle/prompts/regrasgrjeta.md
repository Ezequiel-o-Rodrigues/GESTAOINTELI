Atue como um Engenheiro de Software Sênior. Com base no diagnóstico do nosso sistema de restaurante (PHP + MySQL/MariaDB), preciso implementar um motor configurável de **Taxa de Serviço (Gorjeta)** que permita ao administrador alternar a regra de negócio do estabelecimento a qualquer momento, sem corromper o histórico financeiro já fechado.

Você tem autonomia para ler o banco atual, as migrations e os arquivos PHP/JS para decidir a melhor estrutura de tabelas, colunas e arquitetura de código. **Antes de alterar arquivos críticos ou rodar migrations, me faça perguntas caso encontre ambiguidades no banco em produção (como triggers legadas ou migrations pendentes).**

---

### Lógica de Negócio a Implementar

#### 1. Painel Administrativo (Configurações Isoladas)
O administrador deve poder configurar de forma independente:
* **Status da Taxa:** Ativada ou Desativada globalmente.
* **Percentual Padrão:** Percentual da taxa de serviço (ex: 10%).
* **Modalidade de Distribuição (Seleção Única):**
  1. `GLOBAL` (Rateio geral)
  2. `POR_MESA` (Titularidade da comanda)
  3. `PESSOAL` (Por item lançado)
* **Regra Isolada para Operadores Administrativos (`CAIXA` / `ADMIN`):**
  * Uma flag booleana isolada (ex: `gerar_taxa_caixa_admin`: `SIM` / `NÃO`).
  * **Lógica:** Sempre devemos gravar o `usuario_id` de quem abriu a comanda ou lançou o item (mesmo que seja perfil `caixa` ou `admin`). Porém, se o responsável pelo atendimento/lançamento for `caixa` ou `admin`, o sistema só deve cobrar e distribuir a taxa de serviço se essa configuração isolada estiver ativada. Caso contrário, o atendimento feito por balcão/caixa/admin sai isento de taxa (ou a parte lançada por eles não gera taxa).

---

#### 2. Regras Detalhadas por Modalidade

* **Modalidade A: GLOBAL (Rateio Igualitário)**
  * **Acúmulo:** Toda taxa de serviço válida arrecadada nas comandas fechadas entra para um montante único do período/dia.
  * **Elegibilidade:** O administrador deve poder marcar no cadastro de usuários quais funcionários participam do rateio global (ex: garçons participam, gerente/dono não).
  * **Divisão:** O valor acumulado no período é dividido igualmente entre os funcionários elegíveis ativos (adapte a lógica de período/fechamento ao fluxo atual do nosso módulo de Caixa, já que ainda não temos tabela formal de turnos).

* **Modalidade B: POR MESA (Titularidade da Comanda)**
  * **Vínculo:** A comanda pertence ao usuário que a abriu (`usuario_abertura_id` / titular).
  * **Transferência:** Deve ser possível transferir a titularidade da mesa/comanda para outro funcionário caso haja troca de turno ou repasse de atendimento.
  * **Cálculo:** No fechamento da comanda, 100% da taxa de serviço paga vai para o titular atual da comanda (respeitando a regra isolada caso o titular seja `caixa` ou `admin`).

* **Modalidade C: PESSOAL (Granular por Item)**
  * **Vínculo:** Cada item adicionado em `itens_comanda` grava obrigatoriamente o ID do usuário que o lançou.
  * **Cálculo Proporcional:** No fechamento da comanda, cada usuário recebe a taxa referente aos seus próprios itens lançados (respeitando a regra isolada para itens lançados por `caixa`/`admin`).
  * **Tratamento de Desconto / Pagamento Parcial:** Se o cliente pagar um valor de gorjeta menor que o previsto (ex: desconto na conta ou pagamento parcial da taxa), o valor efetivamente pago deve ser rateado **proporcionalmente** ao valor vendido por cada usuário naquela comanda. Itens cancelados não entram no cálculo.

---

#### 3. Diretrizes de Integridade e Histórico
* **Imutabilidade Histórica:** Comandas já fechadas e relatórios antigos **nunca** podem ter seus valores recalculados se o administrador mudar a modalidade de `PESSOAL` para `GLOBAL` hoje. O sistema deve persistir o resultado calculado da distribuição no momento do fechamento (snapshot financeiro).
* **Fonte Única de Verdade:** Elimine qualquer cálculo duplicado ou conflitante (como triggers antigas no MySQL) para que apenas a nova regra de negócio controle o cálculo da taxa de serviço.

---

### Como proceder agora:
1. Analise os arquivos e proponha o plano de estruturação (tabelas/colunas novas, ajustes nas APIs de abertura, adição de item e fechamento).
2. Liste quaisquer dúvidas sobre o estado atual do banco antes de escrever o código final.