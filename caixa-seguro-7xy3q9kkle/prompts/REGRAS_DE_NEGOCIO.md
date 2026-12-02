# Regras de negócio observadas no GestãoInteli

Este documento resume comportamentos encontrados no código-fonte da aplicação de caixa, atendimento, estoque, administração, RH e cardápio. Não substitui uma política formal aprovada. As referências apontam para a implementação atual; confirme a configuração e as migrações aplicadas no ambiente antes de usar estes pontos como procedimento operacional.

## 1. Perfis e permissões

1. **Os perfis têm acessos diferentes.** `admin` acessa administração, RH, caixa, estoque, relatórios e ajuda; `caixa` acessa caixa, relatórios e ajuda; `estoque` acessa estoque, relatórios e ajuda; `garcom` acessa atendimento e ajuda. `rh` tem acesso às páginas de RH, com ações administrativas limitadas. As páginas de módulo verificam a sessão e o perfil.
   Referências: [permissions.php](../includes/permissions.php#L5-L35), [admin/index.php](../modules/admin/index.php#L1-L5).

2. **As APIs também aplicam permissões por endpoint.** Cada endpoint tem sua própria lista de perfis; por exemplo, fechar comanda é permitido a `admin` e `caixa`, registrar entrada a `admin` e `estoque`, e operar o atendimento de garçom a `garcom`. A permissão da tela não substitui a verificação da API.
   Referência: [api-auth.php](../includes/api-auth.php#L4-L60).

3. **A administração aceita cinco perfis:** `admin`, `rh`, `caixa`, `estoque` e `garcom`. A conta deve estar vinculada a funcionário de categoria correspondente, exceto que o vínculo pode ser opcional para `rh`. Novas senhas e alterações de senha exigem pelo menos oito caracteres e são armazenadas com hash. Não se pode remover o próprio acesso de administrador nem deixar o sistema sem um administrador ativo.
   Referência: [admin/index.php](../modules/admin/index.php#L55-L194).

## 2. Produtos, categorias e cardápio

4. **Só produtos ativos podem ser lançados em comandas.** As telas de caixa, garçom e cardápio listam produtos ativos; a API de inclusão também verifica esse estado. A ativação altera `produtos.ativo`.
   Referências: [caixa/index.php](../modules/caixa/index.php#L18-L29), [garcom/index.php](../modules/garcom/index.php#L14-L24), [adicionar_item.php](../api/adicionar_item.php#L66-L74), [toggle_produto.php](../api/toggle_produto.php#L15-L45).

5. **O cadastro valida os dados principais do produto.** Exige nome de até 100 caracteres, categoria válida, preço não negativo com até duas casas decimais e estoque mínimo/inicial não negativos. Nome público, descrição, opções e imagem do cardápio têm validações adicionais quando esses campos estão disponíveis.
   Referência: [salvar_produto.php](../api/salvar_produto.php#L75-L168).

6. **As categorias são compartilhadas com estoque e relatórios.** Editar ou excluir categoria exige confirmação de backup; a exclusão é recusada se houver produtos associados.
   Referência: [salvar_cardapio.php](../modules/cardapio/salvar_cardapio.php#L25-L87).

7. **O cardápio lista produtos ativos e suas categorias.** O cadastro mantém dados de apresentação e imagens, mas o preço lançado no caixa vem do preço do produto no sistema.
   Referências: [cardapio/index.php](../modules/cardapio/index.php#L1-L37), [salvar_produto.php](../api/salvar_produto.php#L100-L168), [caixa/index.php](../modules/caixa/index.php#L609-L639).

## 3. Comandas e atendimento

8. **A comanda é aberta e as operações de inclusão/alteração exigem que continue aberta.** Quando o mapa de mesas está ativo, a abertura exige mesa livre e nome do cliente. No fluxo de garçom sem mapa, exige nome do cliente ou mesa; o nome tem limite de 120 caracteres e o número da mesa aceita até 20 dígitos.
   Referências: [nova_comanda.php](../api/nova_comanda.php#L30-L88), [garcom_comandas.php](../api/garcom_comandas.php#L39-L95).

9. **Garçons podem atender comanda aberta criada por outro usuário.** A autorização verifica o perfil e o estado aberto da comanda, não a titularidade. O fechamento é restrito a caixa/administração.
   Referências: [garcom-comanda.php](../includes/garcom-comanda.php#L4-L14), [garcom_itens.php](../api/garcom_itens.php#L17-L38), [api-auth.php](../includes/api-auth.php#L9-L18).

10. **Titular/abertura da comanda e responsável pelo lançamento de cada item são informações distintas.** O usuário e o perfil que lançam um item são registrados em snapshots; a modalidade configurada da taxa de serviço determina como esses dados participam do cálculo/distribuição. Não há, no fluxo atual de lançamento, uma comissão percentual por item: a função de comissão retorna zero.
    Referências: [comissao-comanda.php](../includes/comissao-comanda.php#L2-L55), [taxa-servico.php](../includes/taxa-servico.php#L100-L160).

11. **A quantidade lançada deve ser um inteiro positivo, e o produto deve estar ativo.** O item guarda o preço unitário vigente no lançamento e o subtotal correspondente. O total da comanda aberta é a soma dos itens de catálogo não cancelados e dos itens livres.
    Referências: [adicionar_item.php](../api/adicionar_item.php#L20-L36), [comissao-comanda.php](../includes/comissao-comanda.php#L40-L72).

12. **O cancelamento preserva o histórico do item.** O registro recebe data e usuário responsável pelo cancelamento. Reduzir quantidade cancela o registro original e cria outro com a quantidade restante; aumentar cria um registro para o incremento.
    Referências: [comissao-comanda.php](../includes/comissao-comanda.php#L75-L84), [comissao-comanda.php](../includes/comissao-comanda.php#L87-L180), [garcom_remover_item.php](../api/garcom_remover_item.php#L17-L40).

13. **Itens de catálogo em comandas abertas reservam estoque logicamente.** Ao incluir ou aumentar quantidade, o sistema soma as quantidades não canceladas do produto em todas as comandas abertas e recusa a operação se o total reservado ultrapassar o saldo atual.
    Referências: [adicionar_item.php](../api/adicionar_item.php#L66-L87), [garcom_itens.php](../api/garcom_itens.php#L92-L110), [comissao-comanda.php](../includes/comissao-comanda.php#L113-L132).

## 4. Taxa de serviço e fechamento

14. **A taxa de serviço é configurável separadamente da comissão.** A configuração permite ativá-la ou desativá-la, definir percentuais para garçons e equipe, escolher a modalidade (`global`, `por_mesa` ou `pessoal`) e decidir se comandas abertas por caixa/admin podem gerar taxa. Cada percentual deve ficar entre 0% e 100%, e a soma não pode exceder 100%. Configuração ausente ou inválida interrompe o cálculo com erro.
    Referências: [taxa-servico.php](../includes/taxa-servico.php#L1-L37), [admin/index.php](../modules/admin/index.php#L255-L295).

15. **O valor da taxa depende das configurações e dos itens elegíveis.** A taxa é calculada sobre a base de itens cujos lançadores são elegíveis; itens livres também entram nessa base. A modalidade define como a parcela dos garçons é distribuída (por turno, titular da comanda ou lançador, conforme o modo). `valor_total` não inclui a taxa; o valor cobrado é `valor_total + taxa_gorjeta`.
    Referências: [taxa-servico.php](../includes/taxa-servico.php#L100-L160), [taxa-servico.php](../includes/taxa-servico.php#L198-L305), [finalizar_comanda.php](../api/finalizar_comanda.php#L45-L86).

16. **O fechamento é permitido a caixa/administração e só ocorre se a comanda ainda estiver aberta e o caixa estiver aberto.** A API confere se os pagamentos somam o total, bloqueia a comanda durante a transação, valida saldo de estoque, grava o usuário e as datas de fechamento e recusa uma segunda finalização. Se faltar estoque, a operação é recusada sem fechar a comanda nem gravar a baixa.
    Referências: [api-auth.php](../includes/api-auth.php#L9-L18), [finalizar_comanda.php](../api/finalizar_comanda.php#L35-L118), [finalizar_comanda.php](../api/finalizar_comanda.php#L146-L204).

17. **Ao fechar, itens de catálogo não cancelados baixam do estoque e geram movimentação de saída.** O fechamento, as baixas, as movimentações e a gravação do comprovante são feitos na mesma transação. Itens livres entram no total, mas não baixam estoque de catálogo.
    Referência: [finalizar_comanda.php](../api/finalizar_comanda.php#L204-L224).

18. **O fechamento gera e armazena comprovante automaticamente.** O conteúdo inclui dados disponíveis da comanda, identificação do garçom, itens de catálogo não cancelados e itens livres, subtotal, serviço quando aplicável e total a pagar. Os fluxos de impressão também consultam os dois tipos de item.
    Referências: [finalizar_comanda.php](../api/finalizar_comanda.php#L240-L255), [finalizar_comanda.php](../api/finalizar_comanda.php#L301-L352), [comprovante-itens.php](../includes/comprovante-itens.php#L2-L23), [gerar_comprovante.php](../api/gerar_comprovante.php#L61-L110), [imprimir_simples.php](../api/imprimir_simples.php#L35-L62), [caixa/index.php](../modules/caixa/index.php#L690-L718).

## 5. Estoque e perdas

19. **A entrada de estoque registra uma movimentação e incrementa o saldo.** O inventário físico usa uma rotina de inventário para atualizar o saldo para a quantidade contada. O endpoint de entrada não envolve, por si só, as duas operações numa transação explícita.
    Referências: [registrar_entrada.php](../api/registrar_entrada.php#L14-L29), [estoque/index.php](../modules/estoque/index.php#L20-L35).

20. **Produtos ativos geram alertas pelo saldo.** Saldo igual a zero aparece como crítico; saldo positivo menor ou igual ao mínimo aparece como aviso.
    Referência: [estoque/index.php](../modules/estoque/index.php#L70-L80).

21. **A detecção automática de perdas compara entradas, vendas fechadas e saldo atual.** Uma diferença positiva é registrada como perda e valorizada pelo preço atual do produto. A rotina evita duplicar uma perda idêntica ainda não visualizada.
    Referência: [detectar_perdas.php](../api/detectar_perdas.php#L13-L75).

## 6. Relatórios

22. **O relatório de vendas considera comandas fechadas no intervalo informado.** O agrupamento pode ser diário, semanal ou mensal; apresenta quantidade de comandas, valor total, taxa de serviço e ticket médio. O ticket médio usa `valor_total`, sem incluir a taxa de serviço.
    Referência: [relatorio_vendas_periodo.php](../api/relatorio_vendas_periodo.php#L10-L75).

## 7. Pontos de atenção para validação operacional

- **A detecção de perdas não considera todo o histórico de estoque.** A fórmula usa entradas registradas menos vendas fechadas menos saldo atual; valide como estoque inicial, inventários e outros ajustes são representados antes de tratar a diferença como perda confirmada.
  Referência: [detectar_perdas.php](../api/detectar_perdas.php#L13-L43).
- **O comportamento efetivo da taxa depende da configuração do banco em uso.** Verifique `tip_enabled`, percentuais, modalidade, opção de incluir caixa/admin e migrações aplicadas; não infira o valor ativo a partir de um dump ou valor padrão isolado.
