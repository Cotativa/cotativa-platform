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
- **Situação atual: apenas 20 mídias ainda pendentes** — as imagens hero WebP, sem evidência de direitos de redistribuição. Os 20 arquivos Dot Office (18 GLB + 2 BIN) foram recuperados e conferidos por hash contra fontes públicas CC0 na Etapa 6; os 17 arquivos de identidade visual Cotativa seguem íntegros.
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
- **Na conclusão daquela etapa**, 40 binários (20 imagens hero e 20 arquivos de modelos Dot Office) ainda estavam ausentes. **Atualizado na Etapa 6:** os 20 arquivos 3D foram recuperados e auditados; apenas as imagens hero permanecem pendentes.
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
- **Àquela altura:** imagens hero e modelos Dot Office estavam pendentes. Na etapa atual, Dot Office foi recuperado; persistem direitos das 20 imagens hero, testes sanitizados, revisão de dependências/segredos e homologação com rollback antes de trocar a origem.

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

**Pendências obrigatórias à época do PR #4:** revisar 40 mídias. **Agora restam 20 imagens hero** após a Etapa 6. Permanecem: recuperar dependências aprovadas, gerar e auditar manifesto de release, testar transporte HTTP real na homologação com PHP zip/cURL e verificar rollback.

**Validação do PR #4:** segurança e integridade de mídias, sintaxe JavaScript, PHP 8.3 e PHP 8.5 com os testes offline concluídos com sucesso. O teste de download real pela hospedagem permanece pendente.


## Etapa 5 — Auditoria de release e geração segura de manifesto (integrada à main em 04/12/2026 via PR #5)

- O antigo `deploy/release.json` privado é **incremental e incompleto para distribuição pública**. Não será copiado nem usado como snapshot completo.
- Criado `scripts/public_release_preflight.py` com três modos: `audit` (apenas leitura, lista bloqueios), `write` (somente se tudo aprovado e commit limpo) e `verify` (compara manifesto contra commit Git imutável e hashes dos arquivos).
- A lista do pacote deriva da allowlist real do Deploy Center, com exclusão de banco, configs, sessões, backups e scripts de CI. O arquivo `recibo.php` agora está incluído explicitamente nos caminhos de deploy permitidos.
- O manifestador confere mídia ausente, hashes e declarações de revisão de direitos. No PR #5 havia 20 imagens hero e 20 modelos 3D/BIN bloqueados. **A Etapa 6 resolveu os 20 arquivos do Dot Office por correspondência exata com fontes CC0.**
- Novo teste sintético em repositório Git temporário cobre arquivo ausente, publicação bloqueada, registro de direitos, geração pinada, exclusão de segredo e adulteração de SHA. Testes são offline.
- A segurança de CI **não permite** `deploy/release.json` ativo sem media gate e verificação completa do manifesto.
- Documentação de checklist e próximos passos: `migration/RELEASE_READINESS.md`.

**Nenhuma release pública foi criada nem publicada nesta etapa.** A homologação no servidor e aprovação da origem permanecem pendentes.

**Validação do PR #5:** verificação de publicação, testes sintéticos de geração e adulteração de manifesto, sintaxe PHP 8.3/8.5 e JavaScript concluídos com sucesso. Auditoria do commit testado: 298 arquivos instaláveis; 40 mídias ausentes e 40 aprovações de direitos pendentes. O relatório distingue 80 bloqueios (duas condições por arquivo) e não publica release.

## Etapa 6 — Proveniência CC0 e recuperação integral do Dot Office (integrada à main em 04/12/2026 via PR #6)

- **18 modelos GLB de móveis Kenney**: conferidos individualmente com `Hidencod/tge-assets` (pacote `furniture-kit`), com **SHA Git blob SHA-1 e tamanho idênticos em 18/18 arquivos**. A Kenney identifica o pacote como CC0 em https://kenney.nl/assets/furniture-kit.
- **2 buffers BIN dos personagens Quaternius**: conferidos byte a byte via Git SHA contra a versão Standard de `NafisRayan/Animate-Rigged-Humanoid-No-Blender`. `human_female.bin` = `Superhero_Female_FullBody.bin`; `human_male.bin` = `Superhero_Male_FullBody.bin`. A fonte contém `License_Standard.txt` CC0 e o criador confirma em https://quaternius.com/packs/universalbasecharacters.html.
- **20/20 arquivos 3D de volta ao Git público**, sem alterações de bytes: dados de licença, origem, correspondência de hash, revisor técnico e data registrados individualmente em `migration/media-inventory.json` com `reviewed_and_approved`.
- Documentação detalhada, fontes e ressalvas em `migration/ASSET_PROVENANCE.md`. A comparação exata dos personagens se refere aos BIN; os arquivos GLTF descritivos já eram públicos e não são idênticos à origem.
- **20 imagens hero WebP continuam ausentes e aguardando prova de direitos**: o commit privado de inclusão no baseline de setembro de 2026 não comprova autoria nem direito de redistribuição pública.
- A release `deploy/release.json` permanece ausente, por segurança. Não houve alteração de origem, deploy, SMTP, filas, banco ou cron de produção.

**Validação CI do PR #6:** segurança/publicação, inventário SHA, PHP 8.3, PHP 8.5 e JS concluídos com sucesso. Diagnóstico pós-recuperação: **57 arquivos de mídia esperados, 37 presentes, 20 ausentes e 0 erros de integridade**. Pré-flight de release: 318 caminhos instaláveis, 20 mídias ausentes e 20 aprovações pendentes, release bloqueada conforme política.


## Etapa 7 — Auditoria dos WebP e fallback visual seguro (integrada à main em 04/12/2026 via PR #7)

- Reabertos **os 20 WebP originais** do repositório privado para inspeção de contêiner: **20/20 RIFF WEBP + chunk único VP8; sem metadados EXIF, XMP, ICCP ou C2PA**. Os arquivos contêm pixels, mas não prova documental de autoria, licença ou cessão.
- **Imagens hero continuam retidas:** baseline de setembro/2026 e ausência de metadados não autorizam publicar ou redistribuir os 20 arquivos. Nenhuma mudança no inventário de status de direitos.
- `templates/service.php` passa a testar apenas arquivo WebP local que existe e não é symlink antes de construir URL CSS. **Se faltar**, reutiliza a ilustração `service-hero-orbit` do próprio tema. Se existir na hospedagem, mantém a arte original; imagens mobile ausentes usam desktop disponível.
- Novo módulo `app/service_hero_assets.php` limita caminhos a slugs `.webp` sem traversal, com teste offline de caminhos maliciosos, existência local e fallback sob PHP 8.3/8.5.
- Encontrada dependência independente de mídia: `app/bootstrap.php` carrega `config/app.php` e dados locais `data/*` em fallback de conteúdo; tais dados não estão no Git público. **Instalação limpa ainda não foi homologada**: o pacote precisa ser tratado como atualização de uma instância já configurada, mantendo config/DB/conteúdo privados.
- Documentação detalhada: `migration/ASSET_PROVENANCE.md` e `migration/RELEASE_READINESS.md`.

**Sem manifesto novo, troca de origem, envio de e-mail, migração de banco ou deploy de produção.** Os bloqueios de publicação das 20 imagens hero permanecem ativos.

**Validação CI do PR #7:** publicação/segredos, verificação das mídias, teste sintético de manifesto, PHP 8.3 e 8.5 (incluindo fallback WebP) e sintaxe JavaScript concluídos com sucesso. Pré-flight no PR: 319 arquivos instaláveis, 37 mídias presentes, 20 WebP ausentes e direitos pendentes. Nenhuma release foi publicada.


## Etapa 8 — Ensaio de upgrade sem republicar mídias privadas (integrada à main em 04/12/2026 via PR #8)

- **Simulação offline `scripts/public_upgrade_rehearsal.py --assert`:** verifica o commit público e permite **omitir somente** imagens `assets/img/heroes/` ausentes, explicitamente `pending_rights_review`, já cobertas pelo fallback visual da Etapa 7. Não republica imagens, não altera direitos, não gera manifesto de release e não aprova produção.
- Demais mídias faltantes, mídia pendente publicada, configuração privada acidental, falta de fallback ou integridade inválida **bloqueiam** a simulação.
- **Novo pré-flight local de upgrade público:** `admin/app/deploy_runtime_preflight.php` confere instalação/credenciais locais existentes sem lê-las para logs, DB em `SELECT` e disponibilidade de dados de serviços, artigos, casos, segmentos e categorias (arquivos locais ou banco, conforme modo configurado), além de cURL/ZIP.
- O Deploy Center verifica esses requisitos **antes de validar e antes de aplicar** uma release da origem pública. A origem privada existente não sofre alteração de comportamento.
- Testes sintéticos PHP/Python criam apenas diretórios temporários, sem banco real, sem chamadas HTTP, sem SMTP e sem worker.
- A guarda **estrita** de `deploy/release.json` continua exigindo as 20 imagens e suas aprovações. Este ensaio de upgrade é um diagnóstico, não uma liberação de instalação.
- A configuração atual do cotativa.com/admin não foi alterada.

**Pendências reais:** decidir a autoria/licença ou substituição das 20 imagens hero; testar transporte ZIP no ambiente de homologação; conferir runtime da instalação atual, diffs, backup, rollback, qualidade e permissões; liberar manifesto somente após autorização e verificações.

**Validação CI PR #8:** jobs de segurança, JS, PHP 8.3 e PHP 8.5 concluídos com sucesso. Pré-flight do commit testado: `installable_files=320`, `optional_omitted_heroes=20`, `other_blockers=0`, `upgrade_only_candidate=true`, `production_release_ready=false`. O código não gera ou publica `deploy/release.json`, e nenhuma mudança ocorreu na hospedagem.


## Etapa 9 — Teste de ZIP HTTP público e rollback isolado (integrada à main em 04/12/2026 via PR #9)

- O CI executa **uma requisição real a `codeload.github.com`** para um ZIP do próprio commit fixo de QA, lendo arquivos com o mesmo parser seguro do Deploy Center, validando SHA Git e SHA-256, rejeitando alteração e verificando limpeza do ZIP. **Não acessa HostGator nem usa credenciais de produção.**
- Um segundo teste executa as funções reais de staging manual, **backup, escrita atômica e rollback** sobre diretórios temporários, com banco simulado em memória, para arquivos alterados, arquivos novos e falha parcial induzida. **Não acessa MySQL, SMTP ou filas reais.**
- Sem `deploy/release.json`, sem mudança na configuração do Deploy Center, sem publicação das 20 hero WebP e sem deploy.
- Resultado de sucesso no CI demonstra transporte pela rede **do GitHub Actions**, não a conectividade ou as permissões da hospedagem; testes na HostGator ainda serão necessários.

**CI do PR #9 validado:** cinco jobs verdes: segurança/publicação, PHP 8.3, PHP 8.5, JavaScript e probe HTTP de codeload. Download real de **um** ZIP público de aproximadamente 4,04 MB, 4 arquivos comparados por SHA Git e SHA-256, temporário excluído. Teste de escrita/rollback isolado: `PUBLIC_DEPLOY_BACKUP_ROLLBACK_SMOKE_OK applied=2 restored=2 partial=1`. Testes executados no runner GitHub, **não** na HostGator. Nenhum deploy de produção ou manifesto publicado.


## Etapa 10 — Diagnóstico PHP/HostGator sem produção (integrada à main em 04/12/2026 via PR #10)

- Criado `scripts/hostgator_readiness.php`, diagnóstico **CLI-only** para uma instalação **existente**. Requisições HTTP recebem 404. Verifica versão PHP CLI >= 8.3, ZIP, cURL+SSL, PDO MySQL, mbstring, JSON, OpenSSL; presença dos arquivos de configuração/lock (sem ler seus conteúdos); indicadores de gravabilidade de staging, backups e logs; e informa a existência de fallbacks de conteúdo, sem consulta de banco.
- Output JSON contém somente chaves de requisitos/estado e mantém `host_homologated=false`; SQL, PHP Web-SAPI e quota do painel ficam **não testados**. Erros não exibem credenciais, valores de configuração ou caminhos absolutos.
- Com `--network-sha=<SHA exato>`, verifica HTTPS e baixa um ZIP público commit-pinned apenas para diretório temporário, sem extrair ou escrever no site; apaga o temporário ao concluir. Rede fica desligada por padrão.
- Adicionados testes PHP de dados sintéticos e tentativa de vazamento de configuração. O job de rede do GitHub Actions também executará a função HTTPS do diagnóstico, mantendo a prova de download/validação de ZIP da etapa 9.
- `migration/HOSTGATOR_COMPATIBILITY.md`: instruções para uso no plano HostGator com SSH autorizado, comparação PHP CLI/Web e limites do relatório.
- Nenhum acesso realizado à HostGator, banco real, cron, worker, SMTP, produção ou origem privada do Deploy Center. **A release segue bloqueada** pelas 20 WebP hero sem prova de direitos, além da homologação pendente.

**Validação CI PR #10:** cinco jobs aprovados (publicação/segredos, PHP 8.3 e PHP 8.5, JavaScript e ZIP HTTPS real). O teste de relatório com configuração sintética imprimiu `HOSTGATOR_READINESS_SMOKE_OK`; a rotina externa confirmou `HOSTGATOR_NETWORK_LIVE_QA_OK files=2 downloads=1`. No pré-flight, 37 mídias disponíveis e 20 WebP pendentes; `production_release_ready=false`. A HostGator real permanece não testada e nenhum arquivo foi instalado na produção.


## Etapa 11 — Auditoria das dependências locais e entrada do site (integrada à main em 04/12/2026 via PR #11)

- **Descoberta importante:** `index.php` da raiz está ausente das árvores Git atuais de `Cotativa/cotativa-platform` e `Cotativa/cotativa-admin`. Isso não comprova ausência na hospedagem, mas impede tratar a árvore pública como **release completa** do site. O gate estrito agora requer `index.php` no commit público.
- **Dependência funcional:** `app/helpers.php::send_contact_email()` faz `require config/mail.php`, que não é distribuído. Esse arquivo deve permanecer privado e presente na HostGator para não quebrar o formulário de contato.
- A validação de upgrade público do Deploy Center agora exige a presença e legibilidade de `index.php` e `config/mail.php` locais, sem copiar, ler conteúdo ou publicar nenhuma dessas configurações. A origem privada não foi alterada.
- O diagnóstico HostGator CLI adiciona ambos ao relatório seguro, com testes sintéticos que bloqueiam quando faltam.
- O ensaio público de upgrade permite classificar `index.php` como **dependência local de instância existente** somente se o pré-flight realmente o exigir. Essa classificação mantém `host_verified=false` e `production_release_ready=false`, sem criar uma release.
- Novo script `scripts/runtime_dependency_audit.py` audita os includes diretos/literais de PHP rastreados no Git e destaca dependências ausentes ou que não podem ser instaladas. Includes dinâmicos não são cobertos e permanecem sujeitos a homologação.

**Nenhuma validação na HostGator ocorreu nesta etapa.** As 20 imagens hero seguem ausentes do público e com direitos pendentes; `deploy/release.json` permanece inexistente.

**Validação CI PR #11:** cinco jobs aprovados (publicação/segredos, PHP 8.3, PHP 8.5, JavaScript e ZIP HTTPS). Auditoria direta PHP: `static_literal_require_edges=231`, `present_in_release=226`, `host_only=5`, `missing_unclassified=0`, `root_index_tracked=false`. O `index.php` principal permanece uma **dependência separada não versionada**, verificada apenas na hospedagem real, ainda não testada. O audit estrito totaliza **41 bloqueios** (20 mídias ausentes, 20 direitos pendentes e 1 front controller não versionado); o ensaio de upgrade existente registra `host_verified=false`. Nenhuma release ou implantação publicada.


## Etapa 12 — Adaptador público de e-mail preservando configuração do host (integrada à main em 04/12/2026 via PR #12)

- Verificado que `config/mail.php` **não tem histórico rastreado** nos repositórios privado e público consultados; não é possível afirmar que o arquivo real não contenha credenciais sem inspecioná-lo na HostGator. **Não copiamos esse arquivo.**
- Criado `app/contact_mail_config.php` público e instalado pelo allowlist, sem credenciais: carrega o `config/mail.php` existente quando presente e aceita o retorno atual `to`/`from`; quando ausente usa o e-mail do site (alimentado por `runtime_setting('site_email')`) e o remetente `site@` mais domínio. Não escreve banco, não envia SMTP e não altera a função original `mail()`.
- `app/helpers.php::send_contact_email()` usa o novo adaptador; banco de dados e credenciais permanecem privados.
- A exigência de `config/mail.php` foi retirada do pré-flight de upgrade público porque agora há fallback. `scripts/hostgator_readiness.php` informa o override como opcional, sem imprimir seus dados. `index.php` principal permanece obrigatório no host.
- `scripts/runtime_dependency_audit.py` deixa de isentar `config/mail.php` de requires incondicionais, bloqueando regressões; `scripts/public_upgrade_rehearsal.py` exige o novo adaptador e mantém estrita a política de mídias. O manifesto completo também exige esse arquivo público.
- Testes PHP 8.3/8.5 resolvem os e-mails com arquivo ausente, existente, parcial e arquivo PHP local que consulta funções do runtime — tudo com endereços sintéticos, **sem envio de e-mail**.
- Documentação: `migration/RELEASE_READINESS.md` e `migration/HOSTGATOR_COMPATIBILITY.md`.

**Pendente:** inspecionar e testar o override real da HostGator e o formulário em homologação; auditar/versão do roteador raiz `index.php`; revisão de direitos das 20 WebP hero; a release pública segue bloqueada e produção intacta.

**Validação CI PR #12:** cinco jobs concluídos com sucesso — publicação/segredos, PHP 8.3, PHP 8.5, JavaScript e ZIP HTTPS público. `CONTACT_MAIL_CONFIG_SMOKE_OK`, `DEPLOY_RUNTIME_PREFLIGHT_SMOKE_OK` e `HOSTGATOR_READINESS_SMOKE_OK` confirmados em ambas versões PHP. `installable_files=321`, `public_contact_mail_adapter=true`, `other_blockers=0` no ensaio de upgrade existente. A auditoria de inclusão PHP identificou 231 includes literais: **227 públicos, 4 locais, 0 não classificados**. Release completa ainda tem **41 bloqueios**: 20 mídias ausentes, 20 direitos pendentes e `index.php` raiz não versionado. **Sem validação na hospedagem, sem manifesto e sem deploy.**


## Etapa 13 — Identificação da origem do roteador raiz e .htaccess (integrada à main em 04/12/2026 via PR #13)

- **Código-fonte do roteador não recuperado:** `index.php` na raiz não está em `main` dos repositórios público ou privado, nem apareceu em consultas diretas ao histórico ou nas amostras de branches antigas. Há `admin/index.php`, mas ele não é o controlador de rotas do site.
- **Evidência HTTP:** URLs do site principal, contato e páginas de segmentos responderam com conteúdo, confirmando que o site tem roteamento funcional online. HTTP não expõe o PHP que implementa essas rotas e não comprova como funcionam redirecionamentos, formulário POST e SEO.
- **Outra lacuna:** o `.htaccess` principal também não está versionado no Git público. Configuração Apache e regras de reescrita devem ser identificadas na hospedagem, sem assumir que sejam iguais às de outra instalação.
- Novo `scripts/router_source_inspection.php` (somente linha de comando): examina `index.php` e `.htaccess` da instalação local em **leitura**, sem executar o código, imprime apenas hashes, tamanhos, parse PHP e indicadores gerais de roteamento/reescrita. **Não publica nem imprime conteúdo do código ou configuração.**
- Teste `tests/router_source_inspection_smoke.php` com diretórios temporários e conteúdo sintético valida ausência de arquivo, presença, parsing, sinais técnicos, proteção contra symlink e ausência de vazamento no JSON; executado com PHP 8.3/8.5.
- Procedimento em `migration/HOSTGATOR_COMPATIBILITY.md`. A obtenção dos hashes/indicadores **na HostGator real** ainda exige execução por operador autorizado. Nenhuma origem do Deploy Center foi alterada, nenhuma instalação recebeu arquivos e nenhuma release pública foi liberada.

**CI PR #13:** 5/5 jobs aprovados: segurança/publicação, PHP 8.3, PHP 8.5, JS, e transporte público SHA-pinned. `ROUTER_SOURCE_INSPECTION_SMOKE_OK` confirmado nas duas versões PHP. O diagnóstico deve ser executado por SSH autorizado sobre a instalação HostGator para obter evidências reais. **Nenhum acesso à hospedagem, manifesto de release ou deploy de produção** foi realizado.


## Etapa 14 — Mapa de rotas e divergências público/privado (PR #14, concluída)

- Comparação Git em `main`: **435 arquivos públicos e 522 privados**, **404** caminhos compartilhados, **395 idênticos**, **9 divergentes** e **118 apenas no privado**. Nenhum módulo PHP operacional exclusivo do privado foi identificado nessa comparação de arquivos rastreados. Isso **não** prova que os arquivos do host sejam idênticos.
- Criado `app/site_route_contract.php`, função PHP pura de resolução de rotas com dados sintéticos e proteção de Admin/API/endpoints reservados, sem tocar `index.php` real.
- `tests/site_route_contract_smoke.php` testa 11 rotas e 11 caminhos reservados; `migration/PHASE14_ROUTING_AND_PARITY.md` classifica as nove divergências.
- CI público ampliado com dez verificações de módulos pré-existentes; PHP 8.3/8.5, JavaScript, transporte ZIP e segurança **5/5 jobs verdes no PR #14**.

## Etapa 15 — Consolidação de testes públicos e mídias (PR #15, concluída)

- Adicionados **nove testes PHP** e **seis testes Node**, cobrindo Prospector, Finance, Gastos, Dot Office, recuperação SMTP e indicadores do Caçador com fixtures sintéticas.
- Na prova de CI foram corrigidos **três testes antigos desatualizados** (aspas do formulário SMTP, legenda de retomada da fila e interpolação de `$email`), sem alterar envio real, worker ou configuração de banco.
- Dot Office Engine 3 tinha teste ligado ao `deploy/release.json` privado, ausente por segurança. Um teste **somente de código público** foi criado em `scripts/dot-office-engine3-public-smoke.mjs`, sem criar release falsa.
- Mapeados 31 workflows privados e os 8 workflows dos dois repositórios públicos. Os gatilhos privados **não foram desabilitados**, pois apenas copiar testes não garante paridade nem reduz automaticamente consumo privado.
- Inventário de 20 WebP hero continua pendente e não redistribuído. `migration/PHASE15_PUBLIC_CI_AND_MEDIA.md` documenta os bloqueios.

**Validação PR #15:** cinco jobs verdes de publicação/segurança, PHP 8.3, PHP 8.5, JavaScript e ZIP codeload. A conclusão pós-merge de `main` depende do run correspondente.

## Etapa 16 — Homologação HostGator e liberação controlada (diagnóstico público integrado; acesso real ainda pendente)

Procedimento de encerramento em `migration/PHASE16_HOSTGATOR_ACCEPTANCE.md`. Exige relatórios locais read-only, comparação do `index.php` e `.htaccess` de produção, direitos de mídia ou exclusão autorizada, homologação isolada, backup/rollback e autorização antes de ativar One-Click público. **Não realizada: nenhum acesso HostGator confirmado, sem manifesto público e sem deploy de produção.**


### Etapa 16 — Entrega de código PR #16 (04/12/2026)

- Adicionado `admin/app/deploy_host_audit.php`, diagnóstico do host que lê somente `index.php` e `.htaccess` locais, checa sintaxe PHP e retorna flags/hashes sem exportar fonte nem configuração.
- Integração com `admin/api/deploy.php` via `step=host-readiness`, preservando autenticação administradora, POST e CSRF; faz SELECT e exame de arquivos sem alterar banco, SMTP, GitHub, cron, worker ou manifestos.
- Novo botão no Deploy Center, **"Verificar esta instalação"**, e painel para copiar o relatório seguro. O diagnóstico não usa o One-Click, não baixa releases, não modifica a origem e retorna `production_deploy_authorized:false` em qualquer cenário.
- CSS premium e testes `tests/deploy_host_audit_smoke.php` incluindo arquivo ausente, PHP inválido, symlink, não vazamento de strings/caminhos, permissão e CSRF. Os testes foram executados no CI PHP 8.3 e 8.5 com `DEPLOY_HOST_AUDIT_SMOKE_OK`.
- `scripts/public_release_preflight.py` e `scripts/public_upgrade_rehearsal.py` exigem o novo código público, com fixtures sintéticas atualizadas.
- PR público #16 integrado com **5 jobs verdes**: segurança/publicação, PHP 8.3, PHP 8.5, JS e ZIP HTTPS público.

**Limitação decisiva:** o botão somente poderá funcionar depois que a nova versão do código for instalada em uma hospedagem configurada. **Nenhuma sessão HostGator ou servidor está conectado nesta conversa**, logo não foram inspecionados os `index.php` e `.htaccess` reais nem realizadas homologação, troca da origem Git ou implantação. O manifesto completo continua bloqueado pelas 20 WebP sem evidência de direitos, 20 ausências e `index.php` principal não versionado. A conclusão da etapa 16 depende do operador e de testes no ambiente real.
