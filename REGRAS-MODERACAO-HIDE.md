# Regras das pastas de moderação e Hide

## Objetivo

As pastas Hide são áreas internas de retenção, revisão e treinamento dos mecanismos de spam, lixo eletrônico e phishing.

## Destinos das mensagens

Quando o usuário confirmar **Apagar** em uma das caixas de moderação, o sistema deve mover imediatamente a mensagem para a Hide correspondente:

| Caixa de origem | Destino interno |
| --- | --- |
| Spam | Spam/Hide |
| Indesejados | Indesejados/Hide |
| Phishing | Phishing/Hide |
| Lixeira padrão do Roundcube (IMAP `Trash`, exibida como Lixeira) | `Trash.Hide` (exibida como Lixeira/Hide) |

Para o usuário, a ação continua sendo apresentada como exclusão. A mensagem sai da caixa de origem e fica retida para revisão e recuperação administrativa.

## Retenção e exclusão

- Se o usuário confirmar **Apagar** em uma das quatro caixas de moderação, a mensagem vai imediatamente para sua Hide correspondente.
- Após a confirmação, o webmail deve exibir **“Mensagem(s) excluída(s) com sucesso”**. A confirmação não deve informar que a mensagem foi movida.
- Mensagens que permanecerem nas quatro caixas de moderação por mais de 30 dias também são movidas para a Hide correspondente.
- Nenhuma mensagem pode ser apagada pelo sistema. Não deve existir expurgo automático, tarefa agendada de exclusão ou limpeza por sessão.
- A exclusão manual deve ficar indisponível dentro da Hide e ser bloqueada no servidor.
- Mensagens na Hide permanecem para revisão e treinamento até uma futura regra de remoção ser confirmada. Recuperar uma mensagem é uma movimentação para outra pasta, não uma exclusão.
- Mensagens podem ser movidas entre pastas Hide. Para voltar a uma pasta comum, é necessário usar a recuperação administrativa e confirmar a senha da conta de e-mail.

## Visibilidade e avisos

- Usuários comuns não devem ver as pastas Hide nem receber avisos que revelem seu nome.
- O administrador autorizado acessa as pastas Hide pelo modo administrativo (`?admin`).
- No topo das quatro caixas, o usuário deve ver um aviso informando que mensagens com mais de 30 dias serão excluídas permanentemente.
- Para o usuário, **Apagar** continua significando exclusão. Na prática, o sistema move a mensagem para a Hide e não a apaga.

## Escopo

As regras de retenção da Hide não devem ser misturadas com a limpeza de Caixa de entrada, Enviados ou outras pastas comuns do usuário.

## Estado da implementação

Estas regras funcionais estão confirmadas. A correção deve remover o expurgo da Hide, mover mensagens com mais de 30 dias das quatro caixas de moderação para a Hide correspondente e bloquear qualquer exclusão dentro da Hide.
