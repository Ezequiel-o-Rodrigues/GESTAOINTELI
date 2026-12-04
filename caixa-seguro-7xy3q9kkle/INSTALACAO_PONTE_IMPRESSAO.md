# Ponte local de impressão

## Requisitos

- Execute `migracao_impressoras_rede.sql` no banco da aplicação depois de fazer backup.
- Um computador ligado e conectado à mesma rede local das impressoras.
- Python 3.8 ou mais recente instalado nesse computador.
- Impressoras de rede acessíveis por TCP RAW e compatíveis com ESC/POS. O padrão é a porta 9100, mas ela pode ser configurada em Administração > Impressoras.
- A ponte precisa poder acessar a aplicação por HTTPS e as impressoras pelos IPs locais. Não é necessário abrir portas de entrada no roteador.

## Configuração

1. Entre como administrador e acesse **Administração > Impressoras**.
2. Cadastre o IP, a porta e o nome dos destinos Cozinha e Bar. Desative os destinos ainda sem impressora.
3. Na área **Ponte local de impressão**, gere o token e copie-o. Ele só aparece uma vez; se perder, gere outro e atualize a configuração local.
4. Copie `scripts/ponte_impressao.py` para o computador que ficará ligado. Abra o PowerShell na pasta onde salvou o arquivo e configure a URL pública da aplicação e o token:

   ```powershell
   $env:PRINT_AGENT_BASE_URL = "https://seu-dominio/caminho-da-aplicacao"
   $env:PRINT_AGENT_TOKEN = "cole-aqui-o-token-gerado"
   python .\ponte_impressao.py
   ```

   Use como URL a raiz pública onde existe a pasta `api`; não inclua `/api` nem a barra final. O processo deve permanecer aberto. Para uso contínuo, configure variáveis de ambiente persistentes e o Agendador de Tarefas do Windows para iniciar o Python com esse script usando uma conta local restrita.

5. Aguarde o status **online** na tela de Impressoras. As categorias continuam sendo direcionadas para Cozinha ou Bar na configuração de impressão do Cardápio.
6. Faça um pedido de teste e envie o ticket pelo Caixa ou pela tela do Garçom. Com a ponte offline ou sem destino ativo, o sistema mantém a impressão manual pelo navegador.

## Limitações e segurança

- O envio direto usa comandos ESC/POS por TCP RAW. Como os modelos ainda não foram definidos, confirme a compatibilidade e a porta com o fabricante antes de ativar os destinos. Impressoras USB ou que exigem driver/protocolo proprietário não são atendidas por esta ponte.
- O ticket é enviado em ASCII para compatibilidade ampla; caracteres acentuados são normalizados sem acento.
- O sistema considera o ticket enviado quando a conexão TCP aceita os dados; isso não confirma fisicamente a saída do papel. Se a conexão cair depois do envio e antes da confirmação à aplicação, o ticket poderá ser repetido.
- O token é armazenado como hash no banco e a ponte só faz consultas HTTPS de saída. Restrinja seu acesso ao computador local; revogue-o gerando outro token em caso de exposição.
- Falhas de conexão aparecem no terminal da ponte. O ticket retorna aos itens pendentes para uma nova tentativa.
