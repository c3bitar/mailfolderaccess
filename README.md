# MailFolderAccess para Roundcube

Plugin para exibir as pastas IMAP **Indesejados**, **Spam**, **Phishing** e **Lixeira**. Cada uma recebe uma subpasta IMAP real chamada **Hide**. As subpastas Hide só aparecem no Roundcube após a autenticação de um administrador em `?admin`. A caixa de e-mail aberta continua a mesma.

Na primeira sessão, o plugin cria pastas ausentes, assina as quatro pastas principais e cria as subpastas Hide sem assinatura. Mensagens não são movidas nem apagadas durante essa preparação.

## Moderação e retenção

Ao apagar uma mensagem nas caixas de moderação, o Roundcube pede confirmação. Antes de movê-la, o MailFolderAccess solicita ao MailClassification uma nova verificação externa em Indesejados, Spam e na Lixeira padrão. O mesmo fluxo atende à seleção em lote, ao esvaziamento e à rotina de 30 dias.

- Phishing externo em qualquer uma dessas três caixas leva a mensagem para `Phishing.Hide`.
- Spam externo em Indesejados leva a mensagem para `Spam.Hide` se não houver phishing externo.
- Sem esses desvios, o destino é a Hide da origem. Em Phishing o destino é sempre `Phishing.Hide`.
- Sem resultado completo a mensagem permanece na origem. A ação manual mostra um erro. A rotina por idade volta a tentar em nova requisição após cinco minutos.

Instale o [MailClassification](https://github.com/c3bitar/mailclassification) com o hook `mailclassification_external_check`, PHP cURL e `mailclassification_rspamd_endpoint` configurado no Roundcube. Consulte [as regras de moderação](REGRAS-MODERACAO-HIDE.md).

Ao concluir a exclusão manual com sucesso, a interface mostra **“Mensagem(s) excluída(s) com sucesso”**.

Na primeira abertura ou atualização diária do correio em cada sessão, o webmail processa em segundo plano as mensagens com mais de 30 dias de acordo com a data interna IMAP. A rotina usa `BEFORE` e o corte diário em UTC. Cada lote consulta até quatro mensagens por vez. A rotina não apaga mensagens. As pastas Hide mantêm as mensagens para revisão e treinamento. A movimentação manual entre Hide exige o modo administrativo e a recuperação para uma pasta comum exige também a senha do administrador que liberou o acesso.

A cada 15 minutos, o MailClassification verifica as mensagens já retidas em `Trash.Hide` e `Indesejados.Hide`. Resolve primeiro o phishing para `Phishing.Hide` e depois o spam identificado externamente para `Spam.Hide`. A [regra de reclassificação](REGRAS-MODERACAO-HIDE.md) mantém essa etapa separada da exclusão manual e da rotina por idade.

O plugin bloqueia a exclusão manual, a renomeação/exclusão das pastas moderadas e movimentos de Hide para pastas comuns, tanto nos botões como nos hooks do Roundcube. Mensagens podem ser movidas entre pastas Hide por uma conta em modo administrativo. A única forma de restaurar uma mensagem para uma pasta comum é **Recuperar da Hide**: selecione as mensagens, escolha a pasta e confirme de novo a senha da conta administrativa que liberou a revisão. O servidor valida a senha diretamente no IMAP a cada recuperação.

O bloqueio de movimentos e exclusões depende dos hooks `message_move` e `message_delete`, adicionados ao Roundcube 1.7. Use Roundcube 1.7 ou superior e PHP 8.1 ou superior. Para a verificação administrativa é necessário um servidor IMAP fixo em `imap_host` com `ssl://`, `imaps://` ou `tls://`, certificado válido e autenticação por senha. A conexão administrativa usa `imap_conn_options` e exige a validação do certificado e do nome do servidor.

## Autorização

1. Entre na caixa de e-mail que deseja revisar e abra `?admin` no mesmo navegador. Se ainda não houver sessão, o primeiro formulário é o login da caixa a revisar.
2. Na tela **Acesso administrativo**, confira a caixa indicada e digite o e-mail e a senha do administrador autorizado.
3. Após a validação, abra **Hide** sob Lixo Eletrônico, Spam, Phishing ou Lixeira. A consulta usa a conexão da caixa original. A conexão de validação do administrador é encerrada imediatamente.
4. Use **Sair do modo administrativo** ou `?admin=off` ao concluir. A caixa continua conectada. O acesso vale para as abas da mesma sessão por até 15 minutos, sem renovação automática.

O login do administrador deve estar na lista configurada no servidor. Exemplo de configuração no `.env`

```dotenv
MAILFOLDERACCESS_ADMIN_USERS=contato@carlosmichel.net
```

O plugin também aceita vários logins separados por vírgula. A autorização fica vinculada à sessão, à caixa aberta e ao administrador autenticado. A cada requisição o servidor verifica o prazo e a lista de administradores. O plugin não grava a senha administrativa no arquivo de configuração nem na sessão. A verificação respeita o bloqueio de login do Roundcube e limita falhas por caixa.

O plugin lê primeiro a variável de ambiente `MAILFOLDERACCESS_ADMIN_USERS`, depois o arquivo `.env` ao lado do plugin e, por último, a opção `mailfolderaccess_admin_users` na configuração Roundcube. Pode-se indicar um arquivo alternativo com `MAILFOLDERACCESS_ENV_FILE` ou `mailfolderaccess_env_file`.

Permita que o processo PHP leia o `.env`, mas impeça leitura por HTTP. O arquivo `.htaccess` incluído bloqueia acesso direto no Apache quando `AllowOverride` está ativo. Em Nginx, mantenha-o fora da raiz pública e configure o caminho, por exemplo:

```php
$config['mailfolderaccess_env_file'] = '/etc/roundcube/mailfolderaccess.env';
```

Também é possível carregar o `.env` no ambiente do processo PHP ou no `env_file` do Compose que executa o Roundcube.

## Pastas

Por padrão, os nomes IMAP são Indesejados, Spam, Phishing e o valor de `trash_mbox` do Roundcube (normalmente `Trash`, exibido como “Lixeira”). O plugin usa a lixeira padrão e não cria um mailbox `Lixeira` separado. Se o servidor usa outros nomes para as três pastas de moderação, ajuste-os na configuração Roundcube:

```php
$config['mailfolderaccess_unwanted_folder'] = 'Indesejados';
$config['mailfolderaccess_spam_folder'] = 'Spam';
$config['mailfolderaccess_phishing_folder'] = 'Phishing';
$config['mailfolderaccess_hide_name'] = 'Hide';
```

As quatro pastas principais ficam assinadas para aparecerem no Roundcube. Cada subpasta `Hide` é criada como pasta real no IMAP, sem assinatura. O plugin a remove da lista comum e bloqueia tentativas de abri-la diretamente pela interface do Roundcube.

Essa proteção controla o acesso pelo Roundcube. Um cliente IMAP diferente que use as mesmas credenciais da caixa ainda pode listar, mover ou apagar mensagens; para restringir também esse acesso, aplique ACL no servidor IMAP.

## Instalação

Copie a pasta `mailfolderaccess` para o diretório `plugins` do Roundcube e mantenha o `.env` fora do Git. Adicione o plugin à lista já existente em `config/config.inc.php`:

```php
$config['plugins'][] = 'mailfolderaccess';
```

Abra `?admin` e siga o fluxo de autorização acima. A primeira ativação cria as pastas ausentes e atualiza a lista de pastas.

## Licença

MIT.
