# Cotativa Platform — Estado da migração pública

## Snapshot da fonte

Origem: `Cotativa/cotativa-admin`, revisão privada base 4.29.93, sincronizada a partir do código atual, com a correção de status da Peneira validada no CI público. Este repositório foi inicializado com **histórico novo**.

No primeiro snapshot: **371 arquivos rastreados** na branch pública (contra 522 no repositório privado de origem). O pacote contém o núcleo PHP/JS/CSS, o código de Caçador, Peneira, Guardião, Finance Lab, Site Intelligence e módulos restantes, biblioteca MailChecker, scripts, 3 testes offline obrigatórios, testes adicionais aprovados por revisão de endereços e recursos vetoriais SVG.

**Atenção:** é um snapshot para código-fonte e QA, não uma versão pronta para instalar na HostGator.

## O que não foi publicado

- Banco MySQL de produção, conteúdo de clientes no banco, segredos, tokens, sessões, cache, logs e backups de hospedagem.
- Todo o histórico de commits e de logs de Actions do repositório privado.
- 31 workflows privados anteriores, alguns com entradas/callbacks destinados à produção ou suítes dependentes de runners privados.
- 41 arquivos Markdown internos, 20 testes não copiados por conter contatos fora dos domínios de exemplo, 4 marcadores de runtime, uma licença avulsa e o antigo manifesto de deploy.
- **40 mídias binárias ainda pendentes**: 20 imagens hero WebP e 20 modelos Dot Office (GLB/BIN), sujeitos a revisão de procedência e direitos. Os outros 17 arquivos de identidade visual Cotativa já foram recuperados com hash idêntico à origem.
- O manifesto `deploy/release.json` legado (aponta para origem privada e não pode ser usado como pacote de produção do novo repositório).

## O que já foi testado

Workflow público `Cotativa Platform — Public Source QA`:
- Sintaxe PHP 8.3 e 8.5 de todos os arquivos PHP presentes.
- Sintaxe JavaScript / Node.
- Contratos offline de saúde do Caçador, auditoria de envio e Peneira.
- A auditoria detectou divergência no status de rejeição da Peneira. A fonte foi corrigida também no repositório original pelo PR #347, **sem disparar e-mail e sem deploy**.

## Segurança e validação de publicação

- `.gitignore` protege `.env`, configuração real de banco/segredos, logs, backups e sessões.
- Os arquivos importados passaram por uma varredura heurística de padrões reconhecíveis de tokens, PEM e senhas em literais. Essa varredura reduz risco, mas **não prova ausência de segredos inventados em formatos desconhecidos**.
- A cópia pública contém somente código e testes escolhidos; não contém backups ou dados reais de produção.
- GitHub Actions com `permissions: contents: read`, sem secrets e sem deploy automático.

## Etapas restantes para a troca de origem do Deploy Center

1. Completar a migração das mídias binárias obrigatórias, conferindo hashes e licenças.
2. Sanitizar os testes excluídos e auditar as integrações/segredos com revisão manual.
3. Adaptar o manifesto incremental `deploy/release.json` para uma revisão pública, preservando o fluxo One-Click e rollback.
4. Rodar regressões e validar o ambiente de teste com banco fictício. Confirmar PHP, MySQL, cron/worker, SMTP, Guardião e filas **separadamente** no ambiente real.
5. Somente depois alterar a origem do Deploy Center. O `cotativa-admin` privado permanece como referência e rollback até liberação.

## Referências

- Repositório público: https://github.com/Cotativa/cotativa-platform
- PR de migração: https://github.com/Cotativa/cotativa-platform/pull/1
- Correção confirmada na Peneira privada: https://github.com/Cotativa/cotativa-admin/pull/347

## Etapa 2 — Assets de marca e gate de publicação (integrada à main em 04/12/2026)

- Recuperados **17 arquivos de identidade visual Cotativa** (PNG/WebP) da origem privada, preservando **hash Git blob e tamanho**.
- Os **40 binários restantes** (20 imagens hero de páginas e 20 arquivos de modelos Dot Office) continuam ausentes, aguardando conferência de direitos e procedência.
- Inventário auditável em `migration/media-inventory.json`: 57 caminhos, tipo, tamanho, hash SHA-1 do blob original e estado de revisão.
- O CI público verifica os arquivos rastreados, tamanho, integridade e impede importar binários não revisados. Ele admite faltantes registrados em modo **SOURCE_QA**.
- Para um futuro pacote instalável, executar `python3 scripts/migration_assets_guard.py --release-check`. O modo RELEASE **falha intencionalmente** enquanto os 40 arquivos e as revisões estiverem pendentes.
- Nenhum banco, credencial, workflow privado, serviço de e-mail, manifesto de deploy ou alteração de produção foi introduzido por esta etapa.

**Nota:** a inclusão desses assets não equivale à homologação do pacote, à revisão completa de segredos ou à autorização de publicar conteúdo de terceiros.


## Dependências técnicas observadas no Deploy Center atual

- `admin/app/deploy_center.php` ainda usa um repositório legado como fallback de configuração. A origem pública deverá ser **explicitamente configurada** e homologada, sem troca silenciosa.
- A função de leitura GitHub atualmente exige token mesmo para um repositório público; adaptar para acesso público somente após testes da API e dos controles de publicação.
- O parser de releases exige `schema: 1`, produto `cotativa-admin` e um `source_ref` de commit imutável. Gerar o novo `deploy/release.json` a partir do código auditado e de arquivos completos, **não** copiar o manifesto privado.
- Preservar validação de arquivo, backup, staging, healthcheck, rollback, segurança de configuração e bloqueio de operações de e-mail durante os testes.

## Etapa 3 — Compatibilidade do Deploy Center com GitHub público (integrada em 04/12/2026 via PR #3)

- **Opt-in de origem pública:** somente o repositório configurado exatamente como `Cotativa/cotativa-platform` usa API GitHub pública sem token. A origem privada atual continua a exigir token de leitura.
- **Isolamento de credencial:** se houver token privado já salvo e o administrador escolher o repositório público, esse token **não é enviado** nas leituras do manifesto, arquivos ou árvore.
- **Sem mudança automática de origem:** configuração persistida do Deploy Center permanece intacta até uma ação explícita do administrador no painel.
- **CI de regressão ampliado:** entram `deploy_public_source_smoke.php`, `deploy_incremental_smoke.php` e `quick_deploy_finance_mail_smoke.php`; tudo offline, sem banco de produção ou envio de e-mail.
- **Release de produção continua bloqueada:** enquanto faltar mídia ou revisão de direitos, nenhum `deploy/release.json` novo deve ser publicado. Se o arquivo for adicionado, o CI executará obrigatoriamente o gate `--release-check`.
- **Validação pendente:** imagens hero e modelos Dot Office, sanitização de testes remanescentes, revisão completa de dependências e segredos, testes com banco fictício e homologação com rollback antes de selecionar a nova origem no Deploy Center.

**IMPORTANTE:** leitura pública habilitada no código não significa deploy ativado, pacote instalável, publicação de uma release ou alteração no `cotativa.com/admin`.

### Limitação operacional a resolver antes da release pública

O fluxo incremental atual usa a API de conteúdos do GitHub para baixar arquivos individualmente. Leituras públicas sem token têm limite de requisições; portanto **não se deve considerar o One-Click instalável para um pacote grande** sem testar as cotas e preparar uma alternativa segura de download em lote (arquivo de release pinado e validado) ou uma credencial de leitura dedicada, sem aproveitar silenciosamente o token privado.

A validação do CI cobre sintaxe, segurança de publicação e contratos offline, mas **não substitui** teste em hospedagem com banco fictício, dependências, cron, SMTP/IMAP em modo bloqueado, staging, integridade dos arquivos e rollback.

## Etapa 4 — Transporte ZIP imutável para GitHub público (integrada à main em 04/12/2026 via PR #4)

- O fluxo público opt-in passa a utilizar **um único snapshot ZIP do commit `source_ref`** via `codeload.github.com` durante o staging, evitando uma requisição GitHub por arquivo alterado. Não altera o mecanismo autenticado do repositório privado.
- O ZIP **não é extraído diretamente**: cada arquivo é lido por caminho permitido, com limite de tamanho, hash Git obrigatório e SHA-256 quando definido no manifesto. A rotina de staging preserva lint PHP, reaproveitamento do staging validado, backup, escrita atômica e rollback.
- Sem extensão `zip`/cURL, arquivo ausente, fonte divergente, ZIP inválido, hash divergente ou download excessivo, o fluxo **falha fechado**. Há limite de 64 MiB para o ZIP e de 24 MiB por entrada.
- Teste offline `tests/deploy_public_archive_smoke.php` simula ZIP, rejeição de caminho proibido, hash divergente, commit diferente e ausência de arquivo; executado sob PHP 8.3 e 8.5 no CI.
- `.gitignore` e verificação de publicação bloqueiam o caminho `storage/deploy/` usado para staging e backups temporários.
- **Nenhuma release nova foi publicada**, a origem do Deploy Center não foi trocada e não houve deploy, execução de worker ou envio de e-mail.

**Pendências obrigatórias:** terminar a revisão de direitos das 40 mídias, recuperar dependências aprovadas, gerar e auditar manifesto de release, executar teste de transporte HTTP real no ambiente de homologação com PHP zip e cURL e verificar rollback. A taxa e a disponibilidade de rede da hospedagem ainda precisam de teste.

**Validação do PR #4:** segurança e integridade de mídias, sintaxe JavaScript, PHP 8.3 e PHP 8.5 com os testes offline concluídos com sucesso. O teste de download real pela hospedagem permanece pendente.


## Etapa 5 — Auditoria de release e geração segura de manifesto (integrada à main em 04/12/2026 via PR #5)

- O antigo `deploy/release.json` privado é **incremental e incompleto para distribuição pública**. Não será copiado nem usado como snapshot completo.
- Criado `scripts/public_release_preflight.py` com três modos: `audit` (apenas leitura, lista bloqueios), `write` (somente se tudo aprovado e commit limpo) e `verify` (compara manifesto contra commit Git imutável e hashes dos arquivos).
- A lista do pacote deriva da allowlist real do Deploy Center, com exclusão de banco, configs, sessões, backups e scripts de CI. O arquivo `recibo.php` agora está incluído explicitamente nos caminhos de deploy permitidos.
- O manifestador confere mídia ausente, hashes e declarações de revisão de direitos. As 20 imagens hero e 20 modelos 3D/BIN permanecem **bloqueados**, sem presunção de licença ou origem.
- Novo teste sintético em repositório Git temporário cobre arquivo ausente, publicação bloqueada, registro de direitos, geração pinada, exclusão de segredo e adulteração de SHA. Testes são offline.
- A segurança de CI **não permite** `deploy/release.json` ativo sem media gate e verificação completa do manifesto.
- Documentação de checklist e próximos passos: `migration/RELEASE_READINESS.md`.

**Nenhuma release pública foi criada nem publicada nesta etapa.** A homologação no servidor e aprovação da origem permanecem pendentes.

**Validação do PR #5:** verificação de publicação, testes sintéticos de geração e adulteração de manifesto, sintaxe PHP 8.3/8.5 e JavaScript concluídos com sucesso. Auditoria do commit testado: 298 arquivos instaláveis; 40 mídias ausentes e 40 aprovações de direitos pendentes. O relatório distingue 80 bloqueios (duas condições por arquivo) e não publica release.
