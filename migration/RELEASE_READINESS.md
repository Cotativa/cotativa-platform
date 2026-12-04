# Cotativa Platform — Checklist de publicação do One-Click (Etapa 5)

**Status:** preparação técnica, **não autorizado para deploy**. O repositório público é código para QA; a produção continua usando sua origem/configuração existente.

## O que já pode ser calculado sem conexão à produção

O comando abaixo examina a árvore do commit Git atual, lista os arquivos instaláveis aceitos pelo mesmo conjunto de regras do `admin/app/deploy_center.php` e verifica o inventário de mídias:

```bash
python3 scripts/public_release_preflight.py --mode audit
```

Este comando somente **audita**. Ele não cria manifesto, não consulta o HostGator, não executa migrations e não altera e-mails/filas. Enquanto houver pendências, mostra `ready: false` e lista parte dos bloqueios (com total exato).

## Arquivos de mídia ainda retidos

- 17 logos, ícones e PNG/WebP Cotativa: já integrados no Git público, com SHA Git conferido.
- 20 imagens WebP hero da página pública: origem/autorização de redistribuição ainda sem evidência registrada; são **as únicas 20 mídias restantes**.
- 18 modelos GLB de móveis Kenney e 2 arquivos BIN Quaternius: **restaurados**, hashes idênticos às fontes públicas sob **CC0**. Provas em `migration/ASSET_PROVENANCE.md` e `migration/media-inventory.json`.

**Proveniência específica confirmada:** os 20 binários Dot Office coincidem por hash e tamanho com os pacotes públicos CC0 de Kenney (18) e Quaternius (2). Uma análise interna separada cita ativos CC BY-NC 4.0 de outro projeto, mas os 20 arquivos aqui auditados foram comparados diretamente às fontes CC0 identificadas; não atribuir permissões comerciais a quaisquer outros arquivos sem revisão. Para conteúdo com restrição não comercial, obter autorização ou substituir por assets de licença apropriada.

Para cada uma das **20 imagens hero ainda pendentes**, verificar a origem e registrar no `migration/media-inventory.json` o estado `reviewed_and_approved` e `rights_evidence` com `source`, `license_or_authorization`, `reviewed_by` e `reviewed_at`, somente após comprovar o direito de publicação. O mesmo registro já foi preenchido para os modelos CC0. Uma aprovação registrada é trilha de auditoria, **não certificação jurídica automática**.

## Gerador do manifesto público

```bash
# Apenas depois de concluir a revisão e os testes:
python3 scripts/public_release_preflight.py --mode write \
  --version VERSAO_NOVA --min-version VERSAO_MINIMA
```

O comando deve ser executado **em um checkout limpo de um commit Git completo**, com as mídias presentes e aprovadas. Ele cria `deploy/release.json` apenas se todos os requisitos estiverem atendidos, contendo:
- `schema: 1`, `product: cotativa-admin`, versão e versão mínima;
- `source_ref` de **commit imutável** do repositório público;
- a **lista completa** de arquivos permitidos, com SHA Git e SHA-256 por arquivo;
- nenhuma configuração real, histórico privado, sessão, banco, backup ou token.

Após commitar o manifesto, a pipeline executa:

```bash
python3 scripts/migration_assets_guard.py --release-check
python3 scripts/public_release_preflight.py --mode verify
```

A verificação também compara cada caminho e hash com a **árvore do commit referenciado**, não com uma branch mutável.

## Dependências de instalação que não pertencem ao repositório público

A leitura do `app/bootstrap.php` identificou dependências explícitas de **runtime privado**:

- `config/app.php`: configurações operacionais. Este arquivo não está na árvore pública e **não deve** ser copiado automaticamente da produção para o GitHub.
- `data/services.php`, `data/articles.php`, `data/cases.php`, `data/segments.json` e `data/categories.json`: conteúdo local de fallback, usado **somente quando** `runtime_content(...)` não retorna dados salvos. Estes arquivos não aparecem no snapshot público nem na origem privada rastreada.
- Banco MySQL e estado persistido do painel: não podem ser reconstruídos com o pacote Git sozinho.

**Conclusão:** o conteúdo Git público não permite afirmar uma **instalação limpa independente** do sistema. A migração do Deploy Center só pode ser homologada como **upgrade de instância já configurada**, mantendo dados e segredos existentes, até existir um procedimento de inicialização de conteúdo com dados sintéticos ou fontes autorizadas.

A partir desta etapa, `templates/service.php` verifica se os WebP de `assets/img/heroes/` realmente estão instalados, usando o visual vetorial `service-hero-orbit` quando o arquivo falta. A troca é apenas visual e preserva imagens existentes no servidor.


## Etapa 8 — Simulação de upgrade sem republicar 20 imagens hero

É possível verificar se o **código-fonte disponível** pode compor um pacote de atualização de uma instalação existente, mesmo sem incorporar as 20 WebP privadas. Não é necessário declarar licença ou atribuir direitos falsos para executar a simulação:

```bash
python3 scripts/public_upgrade_rehearsal.py --assert
```

A simulação aceita como única exceção **imagens `site_hero` de `assets/img/heroes/`** que simultaneamente estejam ausentes do repositório, marcadas `pending_rights_review` e cobertas pelo fallback visual local verificado em `templates/service.php` e `app/service_hero_assets.php`. **Não permite republicar nenhuma dessas imagens, não altera o inventário, não suprime quaisquer outros erros de integridade, não cria `deploy/release.json` e não concede aprovação de produção.**

Se um GLB, BIN, logo ou outro item obrigatório estiver ausente, ou se qualquer mídia pendente aparecer rastreada no Git público, a simulação falha. O relatório imprime `upgrade_only_candidate` separado de `production_release_ready: false`.

Um segundo controle, `admin/app/deploy_runtime_preflight.php`, impede **validação e aplicação** pelo Deploy Center quando a origem selecionada for `Cotativa/cotativa-platform` e a instalação **não tiver**:
- `config/app.php`, `config/database.php`, `storage/install.lock` e a entrada do Admin disponíveis;
- extensão PHP ZIP e cURL, mais conexão com o banco em modo leitura;
- serviços, artigos, casos, segmentos e categorias presentes nos respectivos arquivos locais ou nas tabelas do banco, conforme `content_source` definido na instalação.

Esse pré-check usa apenas leitura (`SELECT`), não exporta payloads, senhas nem mensagens, e não afeta a origem privada existente. É necessário testá-lo na hospedagem de homologação, **sem disparar SMTP ou worker**.

**Importante:** o gate estrito `scripts/migration_assets_guard.py --release-check` e o comando `scripts/public_release_preflight.py --mode write` continuam exigindo todas as mídias com direitos revisados. O upgrade-only é **um ensaio sem release**, não um desvio oculto das políticas de publicação.

## Etapa 9 — Prova HTTP pública em CI e rollback real em sandbox

A pipeline pública passa a executar **dois testes complementares**:

1. **Download GitHub codeload de verdade:** o job `Public GitHub codeload · One pinned ZIP read-only` usa um checkout do SHA fixo e solicita um único ZIP público de `codeload.github.com`. Reusa `adm_deploy_public_archive_open()` e `adm_deploy_public_archive_file()` de produção; verifica bytes e SHA-1 Git + SHA-256 de quatro arquivos do checkout (PHP, asset WebP de marca e modelo GLB CC0), rejeita arquivo sensível, hash adulterado e outro commit, e confere destruição do ZIP temporário. **Não consulta banco, site ou API da hospedagem, não usa token privado e não cria manifesto.**
2. **Escrita, backup e rollback reais sob `/tmp`:** `tests/deploy_public_backup_rollback_smoke.php` injeta um banco de testes **inteiramente em memória** e usa os métodos reais `adm_deploy_backup_one()`, `adm_deploy_apply_staged()` e `adm_deploy_rollback_run()`, sobre PHPs sintéticos em diretório temporário. Confirma cópia de snapshot anterior, aplicação atômica de arquivo alterado, remoção de arquivo novo no rollback e restauração após uma falha deliberada na segunda aplicação. Não abre conexão MySQL nem toca no host.

Esses testes aumentam a confiança no transporte e na manipulação de arquivos. **Ainda não substituem** o teste HTTP no HostGator (restrições de cURL/zip, rede, WAF, permissões, MySQL em homologação, sessão, locks e backup real), a revisão humana dos 20 WebP, nem a autorização para alterar o repositório de origem do Deploy Center.

## Etapa 10 — Diagnóstico seguro da hospedagem antes da homologação

Novo script CLI de **leitura** em `scripts/hostgator_readiness.php`: o usuário autorizado pode copiar **somente esse arquivo** para a pasta `scripts/` da instalação já existente na HostGator e executar `php scripts/hostgator_readiness.php` a partir da raiz. Um relatório JSON mostra apenas identificadores de requisitos (PHP >= 8.3, ZIP, cURL+TLS, PDO MySQL, arquivos de instalação e permissões aparentes dos diretórios), sem imprimir segredos, caminhos absolutos, conteúdo ou credenciais.

O teste externo é **opcional e explicitamente opt-in**: `--network-sha=<commit imutável>` descarrega um ZIP público para o diretório temporário do PHP, confere prefixo e presença de dois caminhos do código e exclui o temporário. O script nunca entra em produção pelo Deploy Center, não invoca SQL, SMTP, cron ou worker.

**Não é homologação:** o script não confirma PHP Web do domínio, conexão SQL real, banco de testes, nem permissões de escrita efetivas. `host_homologated` permanece `false` mesmo com `local_checks_passed=true`. O CI testa uma instância sintética e a saída HTTPS do runner GitHub; somente o operador da HostGator pode validar a hospedagem real.

Procedimento completo e cuidados em `migration/HOSTGATOR_COMPATIBILITY.md`.

## Etapa 11 — Contrato do front controller e auditoria de dependências PHP

Uma comparação da árvore pública e da árvore atual da origem privada constatou que **nenhuma delas contém `index.php` na raiz do repositório**. Isso não prova que o arquivo não exista na HostGator — apenas que **não há origem Git auditável** para substituir esse front controller num release completo.

Também foi verificada a dependência de `app/helpers.php`: a função `send_contact_email()` carrega diretamente `config/mail.php`, que deve permanecer **privado/local à instalação**. Não publicar `config/mail.php` ou seu conteúdo no Git público.

Proteções adicionadas:
- **Release completa:** `scripts/public_release_preflight.py` inclui `index.php` nos arquivos essenciais de release. Até existir um `index.php` versão pública auditada, o modo estrito continuará bloqueado também por essa ausência.
- **Upgrade de uma instalação existente:** o diagnóstico PHP do Deploy Center (`adm_deploy_public_upgrade_readiness`) passa a exigir que `index.php` e `config/mail.php` existam e sejam legíveis no **servidor que já funciona**, além dos requisitos anteriores. Não cria nenhum deles.
- **Diagnóstico HostGator CLI:** informa `installed:index.php` e `installed:config/mail.php` sem ler nem expor conteúdo.
- **Audit de links diretos PHP:** `python3 scripts/runtime_dependency_audit.py --assert` varre somente `require/include __DIR__ . '/arquivo-literal'` na árvore Git e rejeita dependências diretas ausentes, exceto arquivos classificados explicitamente como **host-only**. Inclui teste sintético. **Não valida includes dinâmicos**, front controller de produção, Composer, conteúdo do banco, SMTP ou a URL de roteamento.

O relatório de upgrade separa uma exceção **somente para o `index.php` que já precisa existir na hospedagem** (`host_verified: false`); ele não promove isso a release completa e exige que o pré-check da hospedagem continue verificando os dois arquivos. Isso é um bloqueio de segurança auditável, não uma conclusão de homologação.

**Próxima validação necessária:** conferir `index.php` e a configuração mail **sem copiar credenciais** para repositórios públicos; planejar como versionar um front controller próprio revisado, compatível com as rotas atuais, em revisão de código separada. Isso deverá ser feito antes de permitir release completa.

## Etapa 12 — Código de e-mail público, configuração local opcional

**Atualização da conclusão da Etapa 11:** o arquivo real `config/mail.php` não aparece em nenhum commit das origens Git consultadas. A hipótese de que ele apenas consulta o banco é plausível, mas **não foi possível auditar seu conteúdo na HostGator**. Não copiar nem recriar esse arquivo atribuindo a ele uma implementação não verificada.

Em vez disso, `app/contact_mail_config.php` publica uma implementação neutra e reutilizável que:
- mantém a prioridade absoluta do arquivo **já existente** `config/mail.php` (quando presente, o PHP original é executado e fornece `to`/`from`, inclusive se consultar o banco);
- quando ausente, utiliza o `email` do site, que `app/bootstrap.php` já recebe de `runtime_setting('site_email', ...)`, e o remetente `site@` + domínio configurado, **sem senha, SMTP, credenciais ou endpoints privados novos**;
- não altera o método de envio `mail()` já usado em `send_contact_email()`; não dispara mensagens durante os testes;
- é parte do **código distribuível público**, enquanto configurações de SMTP, destinatários privados, senhas e tokens permanecem na instalação/banco.

Com o fallback agora incluído e testado no código público, o pré-flight de upgrade e o diagnóstico CLI da HostGator **não exigem mais** `config/mail.php`. Sua presença passa a ser **informativa/opcional**; se estiver presente, continua intocado. A auditoria de dependências passa a **bloquear regressões** que tentem reintroduzir um `require` obrigatório direto para `config/mail.php`.

Limitação: a prioridade do arquivo local está garantida por contrato de código e testes sintéticos, **não pela inspeção da implementação real**. Ainda é obrigatório homologar o formulário com uma caixa de teste, sem enviar e-mails para clientes, e verificar o endereço efetivamente escolhido pela configuração do ambiente. O `index.php` principal segue não versionado e deve ser validado separadamente.

## Verificações externas que permanecem obrigatórias

1. Revisão humana de segredos, licenças e dependências: os scanners heurísticos não cobrem todas as formas de credencial nem certificam direitos.
2. Conferir bibliotecas opcionais de Composer e os motores de vídeo que dependem de Node (não copiar `node_modules` ou bancos para o pacote).
3. Homologar PHP 8.3/8.5 e extensão ZipArchive/cURL **na hospedagem**, com banco de testes e sem disparos SMTP.
4. Simular descarga de ZIP pelo codeload, staging, healthcheck, verificações de versão, lock, backups e rollback sob falhas.
5. Confirmar explicitamente a mudança da origem do Deploy Center e somente então habilitar a release.

**Critério:** nenhum `deploy/release.json` público será incluído enquanto qualquer mídia ou aprovação estiver pendente. O operador nunca deve trocar a configuração de produção só porque o código passou no CI.
