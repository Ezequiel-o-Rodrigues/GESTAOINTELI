# Guia: Cloud API oficial do WhatsApp (Meta)

Este guia explica como ativar as notificações de status dos pedidos de delivery pela Cloud API oficial da Meta. O sistema envia atualizações por um template Utility aprovado; não envia notificações sem o consentimento do cliente registrado no checkout.

## 1. O que você precisa ter

- Um app da Meta configurado com o produto WhatsApp e uma conta WhatsApp Business.
- Um número de telefone habilitado na Cloud API.
- O **Phone Number ID** desse número. Ele é diferente do número de telefone exibido aos clientes.
- Um token de acesso com acesso ao ativo WhatsApp Business e as permissões:
  - `whatsapp_business_messaging`
  - `whatsapp_business_management`
- Um template Utility aprovado no idioma `pt_BR`.
- A extensão cURL habilitada no PHP e conexão de saída HTTPS para `graph.facebook.com`.

O token temporário exibido durante a configuração inicial da Meta serve para testes e pode expirar. Para produção, use um token de usuário do sistema com o ativo WhatsApp Business atribuído. Nunca coloque o token no código-fonte, em arquivos versionados ou em mensagens. Informe-o diretamente no painel administrativo. Se um token for compartilhado ou exposto, revogue-o e gere outro.

## 2. Criar e aprovar o template

No WhatsApp Manager, crie um template com estas configurações:

- **Nome:** `delivery_order_status`
- **Categoria:** Utility
- **Idioma:** `Português (Brasil)` / `pt_BR`
- **Corpo sugerido:**

  ```text
  Olá {{1}}, atualização do pedido {{2}}: {{3}}.
  ```

O sistema preenche as variáveis nesta ordem:

1. Nome do cliente.
2. Protocolo do pedido.
3. Atualização do status (por exemplo, “confirmado e em preparo” ou “saiu para entrega”).

Envie o template para aprovação da Meta. O nome e o idioma configurados no sistema devem corresponder exatamente aos valores aprovados. O template de teste também usa esse template; portanto, ele precisa estar aprovado antes de enviar o teste.

## 3. Aplicar a migração do banco

Faça backup do banco usado pela aplicação e execute:

```text
migracao_ecommerce_meta_whatsapp.sql
```

Execute-a depois de `migracao_ecommerce_delivery.sql` e `migracao_ecommerce_checkout.sql`. Para liberar o recebimento de pedidos, a integração operacional do caixa também deve estar instalada conforme `DEPLOY_HOSTINGER.md`.

A migração adiciona os campos de consentimento por pedido. Pedidos antigos recebem o padrão sem consentimento; por isso, o sistema não enviará notificações para eles.

## 4. Configurar no sistema

No painel, abra **Administração > Delivery online**, na seção **Atualizações pelo WhatsApp**, e preencha:

| Campo | Valor |
|---|---|
| Phone Number ID | ID do número habilitado na Cloud API |
| Versão Graph API | `v27.0` (padrão) |
| Nome do template Utility | `delivery_order_status` |
| Idioma do template | `pt_BR` |
| Token de acesso | Token com acesso e permissões indicados neste guia |

Salve a configuração. O token não será exibido novamente; deixe o campo vazio em salvamentos posteriores para manter o token já armazenado. Ative as notificações somente depois de validar a configuração e o template.

## 5. Validar o número e enviar um teste

1. Clique em **Verificar Phone Number ID e token**. O sistema consulta os dados do número na Graph API; essa verificação não envia mensagem.
2. Informe um número de destino brasileiro autorizado para receber o teste, incluindo DDD. No modo de teste da Meta, o destinatário precisa estar permitido na configuração do app.
3. Clique em **Enviar template de teste**.
4. Se a Meta aceitar a mensagem, ative **Notificações ativadas** e salve.

O teste usa o template e o idioma configurados. Se falhar, confira a mensagem apresentada pelo painel e valide o token, as permissões, o Phone Number ID, a versão da API, o destinatário e a aprovação do template.

## 6. Consentimento no checkout e operação

No checkout, o cliente pode marcar a opção que autoriza o **Espetinho do Júnior** a enviar atualizações daquele pedido pelo WhatsApp. A opção é voluntária: o cliente pode finalizar sem autorizá-las. O sistema registra a escolha e a data/hora; pedidos sem consentimento não recebem notificações.

Para pedidos com consentimento e notificações ativadas, o sistema tenta enviar o template quando o caixa:

- confirma ou recusa o pedido;
- marca o pedido como pronto;
- marca a saída para entrega;
- marca o pedido como entregue.

Se a Meta recusar o envio, a atualização do pedido no caixa permanece salva e o operador pode tentar enviar novamente pela fila. A resposta de sucesso da API significa que a Meta aceitou a mensagem para processamento; não confirma entrega ou leitura. Este módulo não recebe webhooks de status de entrega/leitura.

## 7. Problemas comuns

- **Token inválido ou expirado:** gere um token válido e atualize-o no painel.
- **Permissão negada:** confira se o usuário do sistema tem acesso ao ativo WhatsApp Business e às permissões de envio e gerenciamento.
- **Número não encontrado:** confirme que foi informado o Phone Number ID, não o telefone público.
- **Template não encontrado/recusado:** confira nome, categoria Utility, idioma, aprovação e a ordem das três variáveis.
- **Destinatário de teste recusado:** no modo de teste, adicione/autorize o destinatário no app da Meta.
- **Checkout indisponível após a implantação:** confirme que as migrações de delivery, checkout, operação e Meta foram aplicadas no mesmo banco utilizado pela aplicação.
- **Falha de conexão:** confirme que a extensão cURL está habilitada e que o servidor PHP pode acessar `https://graph.facebook.com`.

## Referências oficiais

- [Messages API](https://developers.facebook.com/documentation/business-messaging/whatsapp/reference/whatsapp-business-phone-number/message-api)
- [Envio de mensagens e janela de atendimento](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages)
- [Consentimento (opt-in)](https://developers.facebook.com/documentation/business-messaging/whatsapp/getting-opt-in)
