# Regras das pastas de moderação e Hide

## Objetivo

As pastas Hide são áreas internas de retenção, revisão e treinamento dos mecanismos de spam, lixo eletrônico e phishing.

## Destinos das mensagens

Ao confirmar **Apagar**, ao esvaziar uma caixa ou na rotina de mais de 30 dias, o sistema determina o destino de cada mensagem antes de movê-la. Em Lixeira, Spam e Indesejados, o MailClassification consulta o Rspamd e verifica sinais externos. Phishing tem prioridade sobre spam.

| Origem | Phishing externo | Apenas spam externo | Sem ambos |
| --- | --- | --- | --- |
| Lixeira padrão (`Trash`) | Phishing/Hide | Trash/Hide | Trash/Hide |
| Spam | Phishing/Hide | Spam/Hide | Spam/Hide |
| Indesejados | Phishing/Hide | Spam/Hide | Indesejados/Hide |
| Phishing | Phishing/Hide | Phishing/Hide | Phishing/Hide |

Phishing segue diretamente para sua própria Hide. Nas outras três caixas, falha, indisponibilidade ou verificação incompleta mantém a mensagem na origem. O resultado de uma mensagem não pode ser aplicado às demais. O sistema nunca usa uma Hide como origem para esta rotina.

Para o usuário, a ação continua sendo apresentada como exclusão. A mensagem sai da caixa de origem e fica retida para revisão e recuperação administrativa.

## Reclassificação entre as Hide

O MailClassification executa uma revisão separada a cada 15 minutos. Ela começa em `Trash.Hide` e `Indesejados.Hide` (Lixo Eletrônico), sem exigir idade mínima ou uma sessão aberta no webmail.

| Prioridade | Condição | Destino na mesma conta |
| --- | --- | --- |
| 1 | Phishing identificado externamente, por revisão confirmada ou pelo modelo interno com pelo menos 80 pontos | `Phishing.Hide` |
| 2 | Sem decisão de phishing e com indicador externo de spam | `Spam.Hide` |
| 3 | Nenhum dos anteriores ou falha de verificação | Manter na origem |

Quando há indicação simultânea de spam e phishing, prevalece phishing. A pontuação interna de spam isolada não autoriza a transferência. As pastas `Spam.Hide` e `Phishing.Hide` ficam fora das origens da revisão automática. A rotina não apaga mensagens, não devolve mensagens às pastas visíveis e não altera a exigência de senha para recuperação administrativa.

O usuário pode classificar mensagens visíveis como Spam ou Lixo Eletrônico. Apenas o sistema atribui phishing no webmail. A movimentação manual de uma mensagem não ensina nem corrige o modelo global de phishing.

## Retenção e exclusão

- Ao confirmar **Apagar**, o processamento começa imediatamente e segue a tabela de destinos.
- Após a confirmação, o webmail deve exibir **“Mensagem(s) excluída(s) com sucesso”**. A confirmação não deve informar que a mensagem foi movida.
- A rotina diária usa a data interna IMAP e aplica a mesma tabela às mensagens com mais de 30 dias. A data de envio declarada no cabeçalho não determina a idade.
- Nenhuma mensagem pode ser apagada pelo sistema. Não deve existir expurgo automático, tarefa agendada de exclusão ou limpeza por sessão.
- A exclusão manual deve ficar indisponível dentro da Hide e ser bloqueada no servidor.
- Mensagens na Hide permanecem para revisão e treinamento até uma futura regra de remoção ser confirmada. Recuperar uma mensagem é uma movimentação para outra pasta, não uma exclusão.
- Mensagens podem ser movidas entre pastas Hide. Para voltar a uma pasta comum, é necessário usar a recuperação administrativa e confirmar novamente a senha da conta de e-mail do administrador que liberou o acesso. A senha da caixa em revisão não substitui a senha administrativa.

## Visibilidade e avisos

- Usuários comuns não devem ver as pastas Hide nem receber avisos que revelem seu nome.
- Ao abrir `?admin`, o administrador informa seu e-mail autorizado e sua senha. A validação preserva a caixa que já estava aberta e mostra somente as pastas Hide dela.
- Para encerrar o acesso, use **Sair do modo administrativo** ou `?admin=off`. O acesso expira após 15 minutos e a sessão normal da caixa continua aberta.
- No topo das quatro caixas, o usuário deve ver um aviso informando que mensagens com mais de 30 dias serão excluídas permanentemente.
- Para o usuário, **Apagar** continua significando exclusão. Na prática, o sistema move a mensagem para a Hide e não a apaga.

## Escopo

As regras de retenção da Hide não devem ser misturadas com a limpeza de Caixa de entrada, Enviados ou outras pastas comuns do usuário.
