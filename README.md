# MailFolderAccess para Roundcube

Plugin para exibir as pastas IMAP **Indesejados**, **Spam**, **Phishing** e **Lixeira**. Cada uma recebe uma subpasta IMAP real chamada **Hide**. As subpastas Hide só aparecem no Roundcube para uma conta administrativa autorizada e depois de abrir o webmail com `?admin`.

Na primeira sessão, o plugin cria pastas ausentes, assina as quatro pastas principais e cria as subpastas Hide sem assinatura. Mensagens não são movidas nem apagadas durante essa preparação.

## Moderação e retenção

Ao apagar uma mensagem em **Indesejados**, **Spam**, **Phishing** ou na lixeira padrão do Roundcube, o Roundcube pede confirmação e move a mensagem para a pasta reservada correspondente. O aviso ao usuário informa que a mensagem foi excluída permanentemente; a cópia de moderação permanece disponível para recuperação administrativa.

Depois da confirmação, a interface mostra **“Mensagem(s) excluída(s) com sucesso”**. Ela não mostra o aviso padrão de movimentação, embora a operação interna preserve a mensagem na Hide correspondente.

Mensagens que permanecerem em **Indesejados**, **Spam**, **Phishing** ou na lixeira padrão por mais de 30 dias são movidas para a Hide correspondente. A verificação acontece na primeira requisição autenticada do dia em cada sessão Roundcube. Nenhuma mensagem é apagada pela rotina, e a Hide não oferece exclusão manual. Mensagens ficam retidas para revisão e treinamento até que um administrador confirme outro processo. Mensagens podem ser movidas somente entre pastas Hide; a recuperação exige a senha da conta.

O plugin bloqueia a exclusão manual, a renomeação/exclusão das pastas moderadas e movimentos de Hide para pastas comuns, tanto nos botões como nos hooks do Roundcube. Mensagens podem ser movidas entre pastas Hide por uma conta em modo administrativo. A única forma de restaurar uma mensagem para uma pasta comum é **Recuperar da Hide**: selecione as mensagens, escolha a pasta e confirme a senha atual da conta de e-mail. A senha é comparada com a credencial cifrada já mantida na sessão Roundcube e não é gravada no `.env`.

O bloqueio de movimentos e exclusões depende dos hooks `message_move` e `message_delete`, adicionados ao Roundcube 1.7. Use Roundcube 1.7 ou superior e PHP 8.1 ou superior. A senha de recuperação exige uma sessão Roundcube que tenha a senha IMAP disponível; autenticação OAuth sem senha em sessão falha de forma fechada.

## Autorização

O Roundcube não oferece um papel global de administrador para plugins. O acesso é autorizado pelo login exato usado no Roundcube. O valor inicial está em `.env`:

```dotenv
MAILFOLDERACCESS_ADMIN_USERS=contato@carlosmichel.net
```

O plugin também aceita vários logins separados por vírgula. A sessão administrativa fica vinculada ao login autenticado e é revalidada em cada requisição. `?admin` ativa o modo; `?admin=off` o desativa. Uma conta fora da lista não consegue ativá-lo.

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

Use `?admin` na URL do webmail para ativar o modo administrativo. Para sair, abra `?admin=off`. A primeira ativação cria as pastas ausentes e atualiza a lista de pastas.

## Licença

MIT.
