# Cotativa — Etapa 16: homologação HostGator e ativação controlada

**Estado (05/12/2026): código público integrado até o PR #17, mas HostGator ainda não homologada ou implantada a partir do novo repositório.**

**Nova evidência:** PR #17 integrado à `main`, com controlador real `index.php` e testes PHP 8.3/8.5 aprovados. Correção de rewrite em `migration/PHASE17_HOST_ROUTER_ACCEPTANCE.md` é somente proposta de homologação, NÃO aplicada na HostGator. A etapa 18 formaliza exclusão segura das imagens WebP ainda sem direitos de redistribuição: `migration/PHASE18_PUBLIC_HERO_EXCLUSION.md`.

Este documento delimita o ÚNICO estágio restante depois dos PRs públicos #14 (contrato de rotas) e #15 (CI sintético ampliado). **Não ativar atualização de produção sem verificação independente.**

## 1. O que já foi comprovado sem hospedagem

- O repositório público contém o Admin e os serviços PHP rastreados da árvore privada, com nove divergências revisadas; o mapa de rotas público é um contrato puro, não o front controller principal.
- Os runners públicos exercitam PHP 8.3/8.5, JavaScript, código de deploy/rollback sintético e codeload ZIP; não usam banco ou SMTP de produção.
- O adaptador de e-mail público preserva um eventual `config/mail.php` existente e consegue utilizar o endereço configurado no site quando ausente.
- **Atualização após o PR #17:** o `index.php` real fornecido pelo operador está versionado na `main`, com rotas fixas protegidas de colisões de slugs. O `.htaccess` raiz e `config/app.php` continuam específicos da hospedagem e não são distribuídos pelo Deploy Center.
- O gate de publicação era bloqueado por 20 WebP hero ausentes e 20 pendências de direitos; o front controller **já está versionado**. A Etapa 18 define a exclusão formal dos 20 WebP da distribuição pública, mantendo o fallback visual existente e as imagens já instaladas no host. **Nenhum manifesto foi emitido e nenhuma homologação HostGator foi realizada.**

## 2A. Alternativa sem Terminal: diagnóstico autenticado no Deploy Center

O código público agora também inclui `admin/app/deploy_host_audit.php` e uma opção **"Verificar esta instalação"** na tela **Admin → Deploy Center**, com resposta em JSON dentro do próprio painel. A opção:
- usa a sessão autenticada de administrador, POST e CSRF do endpoint `admin/api/deploy.php`;
- executa o pré-flight **somente leitura** em modo de upgrade público, independente da origem GitHub salva no Admin;
- confere o PHP **da execução web** (não só CLI), extensões, SQL por `SELECT`, arquivos de conteúdo, presença/sintaxe do `index.php` principal e indícios das regras `.htaccess`;
- informa apenas flags, hashes de arquivos e identificadores técnicos, **sem expor o PHP original, regras Apache, caminhos absolutos, configurações ou credenciais**;
- permite **copiar o relatório** para análise sem abrir terminal;
- em nenhuma hipótese muda a origem, cria manifesto, publica mídias, altera SMTP, executa atualização ou concede permissão de deploy.

**Limite operacional crítico:** essa interface estará disponível **somente depois que os arquivos públicos dessa mudança estiverem instalados na hospedagem por uma atualização previamente homologada e autorizada**. O botão NÃO está presente no Admin atual apenas por constar no GitHub e NÃO resolve sozinho o primeiro acesso à versão real dos arquivos do host. Se for preciso analisar a instalação existente antes de qualquer deploy, usar o diagnóstico CLI abaixo ou uma cópia privada dos arquivos para auditoria.

Um resultado `local_checks_ok: true` **não** libera publicação nem comprova funcionamento das rotas, da configuração Apache, do formulário, do SMTP ou do rollback. O relatório sempre mantém `production_deploy_authorized: false` e `staging_rollback_verified: false`.

## 2. Evidência mínima da HostGator (SSH, operador autorizado)

Em uma instalação já configurada e **sem modificar origem Git, login, banco, SMTP, cron ou workers**, copiar apenas os dois arquivos de diagnóstico para `scripts/` e executar na raiz do projeto:

```bash
php scripts/hostgator_readiness.php
php scripts/router_source_inspection.php
```

Scripts: [hostgator_readiness.php](https://github.com/Cotativa/cotativa-platform/blob/main/scripts/hostgator_readiness.php) e [router_source_inspection.php](https://github.com/Cotativa/cotativa-platform/blob/main/scripts/router_source_inspection.php).

Os relatórios JSON retornam **apenas indicadores, tamanhos e hashes**, sem segredos ou conteúdo do arquivo. A diferença entre PHP CLI e PHP Web deve ser verificada no cPanel. Um JSON bem-sucedido **não prova equivalência de roteamento**.

Para reconstruir e versionar `index.php` com fidelidade, precisamos **auditar o código real em ambiente privado e revisar os redirects e POST**. **Hash ou HTML público não revelam a fonte original**. Nunca substituir por código gerado que só pareça produzir as mesmas URLs.

## 3. Homologação isolada (não produção)

Depois de preservar um backup/snapshot do site e banco, criar ambiente de homologação autorizado com dados de teste e os scripts existentes. Validar:
- home, páginas de serviço, categorias, segmentos, artigos, casos, política, termos, e 404 real;
- páginas administrativas, login, sessão, CSRF, APIs e endpoints de cobrança/diagnóstico;
- POST de contato e configuração do remetente/destinatário com caixa **de teste**, sem contato com clientes;
- rotas canônicas, sitemap, SEO redirects e regras Apache/HTTPS;
- PHP Web-SAPI, conexão MySQL, extensões ZIP/cURL, permissões, staging, quota real e WAF;
- backup, aplicação incremental, proteção de arquivos privados, simulação de erro parcial e rollback real;
- filas, limites, worker/cron e integrações externas **desabilitados durante os testes**, depois avaliados individualmente antes de autorização da produção;
- comportamento da mídia: arquivo hero local quando disponível e fallback CSS quando omitido.

## 4. Decisão sobre as 20 imagens antes da release completa

Há três caminhos que exigem decisão e comprovação:
1. demonstrar direito de redistribuição de cada WebP e aprovar evidências no inventário;
2. criar/adquirir substitutos próprios com licença apropriada e atualizar inventário/referências;
3. especificar formalmente um pacote completo que **não distribui imagens excluídas**, baseado no fallback CSS, com seus efeitos visuais avaliados e testes atualizados.

Hoje a opção 3 **não está implementada nem autorizada no gate de release completa**. A simulação de upgrade de uma instalação existente **não equivale a uma liberação de produção**.

## 5. Critério de encerramento

Somente após relatório real HostGator + revisão do front controller + direitos de mídia ou política formal de exclusão + teste de staging/backup/rollback + consentimento explícito do operador:
- liberar manifesto imutável e auditar SHA-256 de todos os arquivos aprovados;
- conectar o Deploy Center à origem pública **somente após homologação**;
- executar janela de mudança autorizada, acompanhar HTTP, formulário, banco, fila e logs;
- manter rollback imediato e origem anterior disponível;
- registrar SHA implantado, evidências de saúde e resultado final.

**A conclusão do CI não substitui essa homologação. Nenhuma mudança em produção faz parte deste documento.**
