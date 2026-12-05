# Cotativa — Release pública 4.29.94 (manifesto imutável)

**Objetivo autorizado em 05/12/2026:** liberar o **pacote GitHub público** para o Deploy Center, preservando o conteúdo, as imagens já instaladas, a configuração de produção e as rotinas de e-mail/filas.

## Origem e escopo

- Código-fonte base: `Cotativa/cotativa-platform`, branch `main`, com PRs #17 (controlador real) e #18 (exclusão de 20 WebP não licenciados para redistribuição).
- Nova versão nominal: `4.29.94` (imediatamente superior à versão 4.29.93 do código-fonte público e da origem privada consultada).
- Compatibilidade mínima: `4.29.93`. Isso **não prova** qual versão está de fato instalada na HostGator; o Deploy Center deve rejeitar automaticamente versões anteriores.
- Cada arquivo listado na release tem caminho allowlisted, Git blob SHA1 e SHA256, referenciados por um commit Git completo e imutável.
- Os 20 WebP `assets/img/heroes/` **não** fazem parte do manifesto, não são baixados nem apagados do servidor. A Cotativa usa os arquivos locais quando existentes e o fallback visual de serviço quando ausentes.
- O manifesto exclui `config/`, `storage/`, `.htaccess`, `.git/`, segredos, banco, logs, sessões e dados de instalação específicos da HostGator.

## Processo de emissão auditável

1. Fazer merge da alteração de versão após CI de PHP 8.3/8.5, JS, mídias, ZIP, staging e rollback sintético.
2. A workflow `.github/workflows/cotativa-release-candidate.yml` (apenas permissões de leitura) prepara `deploy/release.json` em um runner temporário para o commit exato já integrado, verifica mídia e manifesto e o exporta em fragmentos JSON no log de auditoria.
3. O arquivo `deploy/release.json` só é publicado por commit separado no GitHub depois de reproduzir o JSON gerado; uma nova execução do CI deve verificar igualdade byte-a-byte sem arquivos privados.
4. **Publicar o manifesto não instala a atualização na HostGator**, nem altera a origem GitHub configurada atualmente no Admin. O operador mantém controle do deploy.

## Gates do servidor continuam ativos

O Deploy Center exige versão mínima, sessão administrativa, POST/CSRF, preflight de upgrade público, plano incremental, validação de bytes, staging, backup por arquivo, healthcheck e rollback em falha. Isso reduz riscos, mas **não demonstra** que a configuração Apache, MySQL e permissões da HostGator já foram homologadas.

**Não modificar** PHP via cPanel, `.htaccess`, `config/app.php`, `config/database.php`, mídia privada, destinatários SMTP, limite diário de e-mails, cron ou workers durante a emissão do manifesto. Não realizar configuração automática do Deploy Center nem chamada de implantação.

## Resultado final esperado

- Manifesto `deploy/release.json` rastreado na `main`, versão `4.29.94`.
- GitHub Actions verde, verificação de manifesto rigorosa concluída.
- Instalação de produção **ainda não executada**; a atualização só aparece ao Admin quando a origem pública estiver configurada e a instalação superar todos os gates do servidor.
