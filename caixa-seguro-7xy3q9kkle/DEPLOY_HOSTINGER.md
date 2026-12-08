# Deploy para Hostinger - Estrutura de Pastas

## Estrutura no Servidor Hostinger:
```
public_html/
├── index.php
├── login.php
├── logout.php
├── .htaccess
├── api/
│   ├── adicionar_item.php
│   ├── comandas_abertas.php
│   ├── garcom_comandas.php
│   ├── garcom_itens.php
│   ├── garcom_remover_item.php
│   ├── comanda_aberta.php
│   ├── finalizar_comanda.php
│   ├── garcons.php
│   ├── gerar_comprovante.php
│   ├── imprimir_comprovante.php
│   ├── itens_comanda.php
│   ├── nova_comanda.php
│   ├── produto_info.php
│   ├── produtos_categoria.php
│   ├── registrar_entrada.php
│   ├── relatorio_alertas_perda.php
│   ├── relatorio_analise_estoque.php
│   ├── relatorio_produtos_vendidos.php
│   ├── relatorio_top_categorias.php
│   ├── relatorio_vendas_7dias.php
│   ├── relatorio_vendas_mensais.php
│   ├── relatorio_vendas_periodo.php
│   ├── remover_item.php
│   ├── salvar_produto.php
│   ├── teste_conexao.php
│   ├── toggle_produto.php
│   └── verificar_estoque.php
├── config/
│   ├── database.php
│   ├── paths.php
│   └── auth.php
├── css/
│   └── style.css
├── includes/
│   ├── auth-check.php
│   ├── footer.php
│   ├── functions.php
│   └── header.php
├── js/
│   ├── main.js
│   └── path-config.js
├── scripts/
│   └── fechar-turnos-automaticamente.php
└── modules/
    ├── admin/
    │   ├── index.php
    │   └── admin.js
    ├── caixa/
    │   ├── index.php
    │   ├── caixa.js
    │   ├── producao-impressao.js
    │   ├── comandas-abertas.js
    │   ├── criar_comanda.php
    │   └── impressao-service.js
    ├── garcom/
    │   ├── index.php
    │   ├── garcom.js
    │   └── garcom.css
    ├── estoque/
    │   ├── index.php
    │   └── js/
    │       └── estoque-manager.js
    └── relatorios/
        ├── index.php
        └── relatorios.js
```

## Passos para Deploy:

1. **Fazer upload de todos os arquivos para public_html/**
2. **Configurar banco de dados no config/database.php**
3. **Importar SQL no banco da Hostinger**
4. **Testar conexão**

## Perfis de acesso

- `admin`: acesso completo, incluindo administração e cardápio público.
- `caixa`: frente de caixa e relatórios.
- `estoque`: controle de estoque e relatórios.
- `garcom`: módulo de atendimento; pode criar e atualizar apenas as próprias comandas abertas.

As permissões são verificadas nas páginas e nas APIs; ocultar um link na navegação não substitui a validação do servidor.

O login, o painel inicial, a navegação compartilhada, o cabeçalho do caixa e a listagem/filtros do estoque usam React 18 via CDN e o arquivo `js/react-app.js`. Os modais e operações de estoque, assim como as demais telas operacionais, continuam usando Bootstrap e os endpoints PHP atuais durante a migração gradual, sem etapa de compilação no deploy.

## Módulo Garçom

Antes de enviar a versão com o módulo Garçom, faça backup do banco e execute
`migracao_modulo_garcom.sql` no banco do sistema. A migração amplia os perfis
de usuário e adiciona à comanda os dados de cliente, mesa e usuário responsável.
Cadastre contas com perfil **Garçom** na Administração; elas não recebem acesso
ao caixa, estoque, relatórios ou administração.

## Preparação das modalidades de gorjeta

Antes de enviar a versão do motor de taxa de serviço, faça backup e execute
`migracao_motor_gorjetas.sql` no banco do sistema. A migração adiciona os
campos de autoria, titularidade e snapshot financeiro, além das tabelas de
turnos e distribuição. Comandas fechadas não são recalculadas; as opções novas
iniciam desativadas com percentual padrão de 10%. A trigger legada
`aplica_taxa_gorjeta` é removida, se existir. Execute as verificações no final
do script antes de publicar o código da aplicação.

Em seguida, execute `migracao_vinculo_garcons_usuario.sql`. Ela adiciona o
vínculo entre o cadastro legado de garçons e as contas de usuário, sem tentar
associar registros por nome. Antes de abrir comandas pelo cadastro legado,
vincule cada garçom ativo à sua conta na Administração. Não publique a versão
que consulta `garcons.usuario_id` antes de executar esta migração.

Para habilitar as duas fatias da taxa única, execute também
`migracao_taxa_servico_duas_fatias.sql` antes de publicar o código atualizado.
Ela preserva o percentual antigo como percentual dos garçons, inicia o
percentual da equipe em 0% e não altera comandas fechadas. O caixa exige um
turno aberto quando houver distribuição GLOBAL dos garçons ou qualquer
percentual destinado à equipe; os participantes de cada grupo são fotografados
na abertura do turno. A taxa cobrada do cliente é a soma dos valores calculados
para as duas fatias, e a antiga comissão por item deixa de ser gerada em novos
lançamentos.

Para configurar os horários dos turnos operacionais, execute
`migracao_turnos_operacionais_configuraveis.sql` depois de
`migracao_motor_gorjetas.sql` e antes de publicar esta versão. O administrador
configura quantos turnos diários desejar, com nome e horários; os horários não
podem se sobrepor e podem atravessar a meia-noite. Ao abrir o turno no Caixa,
o sistema associa o turno correspondente ao horário atual. A abertura e o
fechamento continuam manuais. Fora dos horários configurados, a abertura exige
uma justificativa, que fica registrada no histórico do turno. A configuração
fica em **Administração > Turnos**.

Para habilitar os fluxos de impressão, pagamento na mesa, escala por turno e
fechamento automático, faça backup e execute
`migracao_fluxos_operacionais_restaurante.sql` depois das migrações de turnos,
funcionários e taxa de serviço. A migração cria os vínculos funcionário-turno,
preserva o rateio atual associando os funcionários existentes a todos os turnos
cadastrados e adiciona snapshots de produção e horários ao abrir o turno.

Em **Administração > Impressoras**, crie os destinos que o negócio utiliza e
associe cada categoria a um destino ou a "Não imprimir". A impressão é opcional:
sem destinos, nenhum ticket de produção é gerado. Caixa e Garçom abrem a janela
padrão do navegador, onde o operador escolhe uma impressora já disponível no
computador. Após confirmar que imprimiu, os itens deixam de aparecer como
pendentes. Cancelamentos de itens já impressos geram um ticket de cancelamento.

Em **Administração > Pagamentos**, escolha pagamento somente no caixa, somente
na mesa ou ambos. O pagamento na mesa é finalizado pelo garçom, mas continua
exigindo um caixa aberto e é registrado na sessão financeira para conferência.
O administrador pode finalizar como operador supervisor.

Na edição do funcionário, selecione todos os turnos em que ele trabalha. Novos
turnos e funcionários começam associados à equipe ativa para preservar o
comportamento existente; ajuste a escala conforme a operação do restaurante.
As gorjetas passam a ser distribuídas somente entre os funcionários associados
ao turno correspondente.

O fechamento automático é opcional e vem desativado. Ative-o em
**Administração > Turnos** e configure no hPanel uma tarefa Cron para executar
o script a cada minuto, usando o caminho absoluto do PHP CLI e do arquivo no
servidor, por exemplo:

```text
/usr/bin/php /home/USUARIO/domains/DOMINIO/public_html/scripts/fechar-turnos-automaticamente.php
```

O script só fecha o turno operacional associado a um horário configurado e
quando não há comandas abertas. Se houver comandas, o turno permanece aberto
e marcado para fechamento manual, mesmo depois de as comandas serem fechadas.
O fechamento financeiro do caixa não é automatizado:
continua exigindo a conferência de valores pelo operador.

Para habilitar as categorias operacionais, faça backup e execute
`migracao_categoria_funcionarios.sql` depois das migrações do motor de gorjetas,
do vínculo com usuários e das duas fatias. Em seguida, execute
`migracao_normalizacao_funcionarios.sql`. Ela cria o cadastro central
`funcionarios`, migra para ele os garçons existentes e cria um cadastro de
funcionário para cada conta existente sem associação. A migração preserva os
registros legados usados pelas comandas, mas remove de `garcons` os campos
duplicados de e-mail, categoria e vínculo com usuário; a associação passa a
existir somente em `usuarios.funcionario_id`. Não execute novamente as
migrações legadas de e-mail, vínculo ou categoria depois da normalização.

O cadastro de funcionários inclui todas as categorias e não exige conta. A
tabela `usuarios` continua contendo somente contas de acesso: cada conta deve
ser associada a um funcionário da mesma categoria de acesso (Admin, Caixa,
Estoque ou Garçom). Um funcionário pode não ter conta. Para garçons, informe
também o código usado para abrir comandas e associe uma conta ativa com perfil
Garçom antes de liberar o acesso.

A fatia específica dos garçons considera somente funcionários Garçom ativos
com conta ativa. A fatia da equipe inclui igualmente todos os funcionários
ativos de qualquer categoria, exceto Garçom, mesmo sem conta. Assim, um garçom
não recebe a fatia geral da equipe além da fatia própria. A migração cria
snapshots e tabelas de distribuição por funcionário, preserva os registros
financeiros anteriores e não recalcula comandas fechadas. O perfil que abriu a
comanda também é fotografado para o filtro Caixa/Admin, e o estado desse filtro
fica registrado no snapshot do fechamento.

Pagamentos parciais e registro de meios de pagamento não fazem parte desta
migração. A tabela `turno_caixa_atual` é um controle singleton que deverá ser
bloqueado dentro das transações pelo código da aplicação para manter um único
turno aberto por restaurante.

Para habilitar o submódulo administrativo de metas e pagamentos, execute
`migracao_metas_pagamentos_funcionarios.sql` no banco do sistema de caixa
depois de `migracao_normalizacao_funcionarios.sql`. O módulo registra metas
gerais ou por funcionário, incluindo uma meta individual aplicada de uma vez a
todos os garçons ativos. O ranking dessa meta é calculado pelas vendas fechadas
atribuídas a cada garçom, sem incluir taxa de serviço; uma bonificação opcional
fica marcada como atingida quando o funcionário alcança o valor-alvo e entra
na folha mensal do RH. O relatório de remuneração pode ser exportado em CSV.
Comissões e gorjetas são
consultadas dos valores já registrados, sem recalcular percentuais. Se a tabela
de metas já existir, execute essa migração novamente para adicionar o escopo e
a bonificação e o salário base obrigatório dos funcionários, preservando os
dados existentes. Funcionários cadastrados antes da migração recebem salário
base de R$ 0,00; informe o valor correto em cada cadastro. O relatório de
comissões soma o salário base mensal, as comissões/gorjetas e as bonificações
de metas ativas atingidas que terminam no período selecionado.

Para separar as rotinas de pessoas das configurações do software, execute
`migracao_modulo_rh.sql` depois de `migracao_normalizacao_funcionarios.sql`,
`migracao_modulo_garcom.sql` e
`migracao_metas_pagamentos_funcionarios.sql`. A migração libera o perfil
`rh`, adiciona a categoria Recursos Humanos ao cadastro de funcionários e cria
as tabelas para folhas mensais e seus descontos. Cadastre funcionários da
equipe de RH na categoria Recursos Humanos; o vínculo da conta com esse
funcionário é opcional. O perfil RH acessa somente o módulo RH e a Ajuda. O RH
reúne cadastro de funcionários, metas, taxa de serviço e folha mensal.

A folha é atualizada quando aberta ou atualizada pelo RH enquanto estiver em
aberto. Selecione um mês-calendário e todos os funcionários ou um funcionário
para um acerto individual. O salário base é considerado integral no mês; o
demonstrativo discrimina comissão por item, cada tipo de gorjeta, bonificações
de metas ativas atingidas e descontos informados manualmente pelo RH. O sistema
não calcula INSS nem outras alíquotas legais. A confirmação de pagamento pode
ser individual ou para todos os funcionários e arquiva os valores, que deixam
de ser recalculados. Descontos podem ser removidos enquanto a folha estiver
aberta. As folhas arquivadas e os descontos ficam preservados no banco.
Registros de pagamentos manuais feitos antes do módulo RH continuam na tabela
legada `pagamentos_funcionarios` e não são convertidos automaticamente em folhas.

## Migrações do cardápio integrado

Antes de enviar a versão que consulta o cardápio público, faça um backup completo do banco e dos arquivos de imagem. No banco usado pelo sistema de caixa, execute `migracao_cardapio_integrado.sql` no phpMyAdmin. O script cria a tabela de opções se estiver ausente e adiciona os campos públicos apenas se ainda não existirem, podendo ser reaplicado com segurança.

Opcionalmente, execute `migracao_imagens_cardapio.sql` depois de enviar as imagens legadas ao servidor; ela só preenche imagens vazias para nomes de produtos previstos no script.

As alterações não copiam nem alteram produtos, preços, estoque ou vendas. Categorias são compartilhadas com o estoque e relatórios; renomear uma categoria ou reclassificar produtos também altera o agrupamento histórico por categoria. A exclusão de categorias com produtos é bloqueada até a reclassificação.

Não apague imagens antigas durante a implantação; arquivos novos são salvos em `public/images/menu/products`. A reversão opcional da nova tabela e dos campos está comentada no arquivo SQL e só deve ser usada após confirmar que todos os dados de apresentação podem ser descartados.

Para usar imagens por URL em produtos ou subcategorias, execute novamente a versão atualizada de `migracao_cardapio_integrado.sql` após fazer backup. Ela adiciona os campos de URL sem apagar dados ou imagens existentes. O botão de pesquisa abre o Google Imagens; copie o endereço HTTPS direto de um arquivo autorizado para uso. A exibição prioriza um arquivo local válido, depois a URL HTTPS salva e, por fim, a imagem padrão. A URL é carregada pelo navegador, portanto alguns sites podem bloquear exibição externa; nesses casos, envie o arquivo pelo formulário.

## Base do e-commerce de delivery

O cardápio público existente continua sendo a experiência de consulta para clientes no salão. A loja de delivery fica em uma tela separada (`public/loja.php`) e é acessada pela opção "Conhecer a loja online" no seletor de delivery do cardápio.

Antes de publicar essa etapa, faça backup e execute `migracao_ecommerce_delivery.sql` no banco do sistema de caixa. A migração cria os snapshots iniciais dos pedidos/itens, as áreas de entrega e adiciona `produtos.disponivel_delivery`, iniciando os produtos como indisponíveis para entrega. Em **Administração > Delivery online**, configure o WhatsApp (+55), horário, bairros/taxas e selecione os produtos que poderão aparecer na loja.

A loja apresenta somente os produtos habilitados. O cardápio de mesa e seus itens não são alterados.

### Carrinho e checkout

Depois da migração inicial, faça outro backup e execute `migracao_ecommerce_checkout.sql`. Ela adiciona adicionais pagos vinculados a produtos, uma chave de idempotência para evitar pedidos duplicados e a configuração `delivery_checkout_enabled`, que permanece desativada por padrão. O módulo **Administração > Delivery online** permite cadastrar adicionais com preço próprio.

O checkout valida novamente produtos, adicionais, estoque, bairro, taxa, horário e forma de pagamento no servidor. Registra o pedido e os snapshots de preço em uma transação antes de abrir o WhatsApp. O pedido fica como `AGUARDANDO_CONFIRMACAO`; `delivery_checkout_enabled` permanece desativado até a instalação da integração operacional descrita abaixo.

O checkout atual é como visitante e não busca endereço anterior apenas pelo telefone. A consulta de pedidos anteriores exige uma forma de verificação do cliente, que será definida separadamente para evitar expor dados pessoais.

### Integração ao caixa e à produção

Faça backup e execute `migracao_ecommerce_operacao.sql` depois de `migracao_fluxos_operacionais_restaurante.sql` e `migracao_impressoras_rede.sql`. Essas migrações anteriores fornecem os destinos de impressão usados pelos tickets; confira a configuração de **Administração > Impressoras** para que as categorias tenham destinos ativos.

Em **Administração > Delivery online**, ative **Recebimento de pedidos online** somente depois de validar telefone, horário, bairros e produtos. No caixa, abra **Pedidos delivery**: a lista atualiza a cada 15 segundos e permite confirmar/recusar pedidos, marcar preparo/pronto/saída/entrega e ativar um alerta sonoro. Confirmar cria uma comanda aberta vinculada ao pedido e reserva os itens no estoque; essa comanda aparece na lista normal do caixa.

Para enviar os itens à cozinha, selecione a comanda no caixa e use **Tickets de produção**. A impressão continua sendo iniciada e confirmada pelo operador no navegador. O estoque é efetivamente baixado quando a comanda é finalizada com o pagamento, seguindo o fluxo normal do PDV. As notificações de status pelo WhatsApp podem ser habilitadas conforme a seção abaixo.

### Notificações de status pela Evolution API

Em **Administração > Delivery online**, informe a URL base da Evolution API, o nome da instância e a chave da API. Em desenvolvimento local, `http://localhost:8080` e `http://host.docker.internal:8080` são aceitos; em produção, use HTTPS. HTTP é bloqueado para hosts públicos. A chave fica armazenada no servidor, não é exibida novamente no formulário e não deve ser compartilhada; proteja também o acesso ao banco e aos backups. Use **Enviar teste** para validar a conexão e o número do destinatário antes de ativar as notificações.

O endereço `localhost` é resolvido pela máquina/contêiner onde o PHP está executando. Se o PHP estiver em outro contêiner Docker, use um endereço alcançável por ele, como `host.docker.internal` quando disponível.

Use **Verificar conexão da instância** para consultar `connectionState`. Para parear o WhatsApp e escanear o QR, use o Evolution Manager da instância. Com as notificações ativadas, o sistema envia mensagens quando o pedido é confirmado, recusado, marcado como pronto, sai para entrega ou é marcado como entregue. Se o provedor estiver indisponível, a atualização do pedido continua; o caixa apresenta um aviso e permite tentar enviar a notificação novamente. A resposta aceita pela Evolution API não confirma entrega ou leitura da mensagem; isso exigiria configurar webhooks de status. A extensão cURL do PHP precisa estar habilitada no servidor.

Para acompanhar conexão e QR no painel, informe em **Origem do sistema acessível pelo contêiner Evolution** o esquema, host e porta que o contêiner consegue alcançar (por exemplo, `http://172.18.128.1:8000`) e clique em **Configurar webhook**. O sistema monta o caminho real de `api/evolution_webhook.php`, cria um token aleatório e autentica o callback com esse token na URL; a Evolution recebe apenas os eventos `CONNECTION_UPDATE` e `QRCODE_UPDATED`. O QR temporário é exibido somente na área administrativa. Não use `localhost` nesse campo: dentro do contêiner, ele apontaria para o próprio contêiner, não para o servidor PHP.

## Custo opcional de produto nos relatórios

Para cadastrar custo unitário opcional e habilitar a estimativa de margem bruta, faça backup e execute `migracao_custo_produto.sql` no banco do sistema de caixa. Produtos existentes permanecem com custo vazio; o preenchimento não é obrigatório. A matriz calcula margem e classificação somente para produtos com custo informado e aplica o custo atual do cadastro também a períodos históricos. O cálculo não representa lucro líquido e não inclui impostos, taxas, mão de obra ou ficha técnica.

## Impressão de pedidos

Para habilitar destinos opcionais e configurar para onde cada categoria envia
seus tickets, faça backup e execute `migracao_impressoras_rede.sql` no banco da
aplicação, após `migracao_fluxos_operacionais_restaurante.sql`. Em seguida, acesse **Administração > Impressoras** para criar os
destinos que o negócio utiliza e distribuir as categorias. Sem destinos
cadastrados, a impressão de produção permanece desativada. Nesta versão, os
tickets usam a janela padrão do navegador, sem serviço de impressão local; a
impressora precisa estar disponível no computador ou navegador utilizado.