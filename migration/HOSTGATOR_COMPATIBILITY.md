# Cotativa — Diagnóstico HostGator sem alteração de produção (Etapa 10)

**Objetivo:** obter fatos do ambiente PHP/HostGator **antes** de qualquer troca de origem, release ou atualização. O script apenas inspeciona a instalação já existente e, se for explicitamente solicitado, baixa **um** ZIP público temporário no diretório de temporários do sistema.

## Princípios de segurança

- A execução é **restrita à linha de comando (CLI)**; pedidos HTTP ao arquivo retornam `404`, sem dados. Não oferecer URL pública como alternativa ao terminal.
- O diagnóstico offline **não faz SQL, SMTP, chamadas HTTP, cron, worker, deploy, cópia de dados ou leitura de conteúdo dos arquivos de configuração**. Apenas verifica presença, legibilidade e indicadores de permissões.
- O código não imprime usuário/senha, tokens, endereços reais do sistema de arquivos, variáveis de ambiente, valores de configuração, dados de clientes ou conteúdo do banco.
- O teste de rede só ocorre com `--network-sha=<40 dígitos hexadecimais>`; usa HTTPS/TLS e commit imutável do repositório público, valida o ZIP e **exclui a cópia temporária**, sem extração e sem instalar arquivos.
- Resultados `local_checks_passed: true` **não significam ambiente homologado**. O campo `host_homologated` continua `false`; conexão ao MySQL, PHP Web-SAPI e backups reais ficam `not-tested`.

## Como executar na hospedagem com acesso autorizado

1. Identificar a raiz **já instalada** da Cotativa; no cPanel, geralmente será um diretório da hospedagem, que **não deve ser adivinhado**. Não editar a produção e não trocar configurações para realizar este diagnóstico.
2. Copiar manualmente apenas `scripts/hostgator_readiness.php` desta revisão pública para a pasta `scripts/` **dentro dessa raiz**, preservando o caminho relativo. Essa operação é o único passo manual fora do GitHub; o arquivo não entra no manifesto de deploy.
3. No **terminal SSH do mesmo ambiente**, entrar na raiz e conferir `php -v`. A HostGator orienta o uso de SSH segundo o plano, e o PHP CLI pode diferir do PHP Web do domínio. Conferir a versão ativa no Gerenciador MultiPHP antes de interpretar o diagnóstico.
4. Rodar apenas a checagem local:

```bash
php scripts/hostgator_readiness.php
```

5. Conferir `blocking`, `warnings`, `checks` e `local_checks_passed`. O relatório JSON tem somente identificadores de requisitos. **Não enviar credenciais, arquivos de configuração, exportação do banco, .env ou prints com senhas.**
6. Para testar saída HTTPS da hospedagem, executar de forma **opcional**, com um SHA público exato conhecido:

```bash
php scripts/hostgator_readiness.php --network-sha=<SHA_PUBLICO_DE_40_CARACTERES>
```

O segundo comando baixa um ZIP público para a pasta temporária do PHP e o remove no final; não grava dentro da instalação Cotativa. É importante conferir a cota disponível e o suporte ao diretório temporário do plano. Se `network:codeload` falhar, **não** fazer deploy para tentar consertar.

## Requisitos adicionais detectados na Etapa 11

O front controller `index.php` da raiz **não está versionado** nas árvores atuais dos repositórios público e privado, e deve existir na instalação HostGator antes de qualquer upgrade público. A versão que está na hospedagem ainda não foi analisada, portanto não assumir compatibilidade do roteamento.

O formulário de contato chama `send_contact_email()`, que exige `config/mail.php`. Esse arquivo deve continuar local e **nunca ser enviado à conversa ou ao repositório**, pois pode conter destinatários e dados de envio. O diagnóstico exibe apenas `installed:index.php` e `installed:config/mail.php` como `ok` ou `blocked`. Não lê o conteúdo de nenhum dos dois.

**Uma checagem de existência não comprova comportamento.** Homologar rotas do site e o formulário com destino de testes, sem enviar e-mails reais, somente após aprovar o ambiente isolado.

## Ajuste da Etapa 12 — E-mail local opcional

A exigência de `config/mail.php` descrita na Etapa 11 foi substituída por um adaptador público: `app/contact_mail_config.php`. Se o arquivo privado já existir, o adaptador o carrega **sem alterar sua execução**; na ausência, usa o endereço do site configurado por `app/bootstrap.php` e o remetente `site@<domínio>`. Isso não depende de senha SMTP no repositório.

O relatório de HostGator agora apresenta `optional:config/mail.php` com `present` ou `optional-absent`, **sem bloquear o upgrade quando ausente**. O arquivo `index.php` da raiz, as credenciais de banco, o lock e a configuração do site seguem obrigatórios para a atualização de uma instalação existente.

Não copiar o `config/mail.php` real para GitHub sem inspeção de código e credenciais. Homologar separadamente destinatário efetivo, remetente e funcionamento do formulário com dados sintéticos antes de qualquer troca de origem.

## Etapa 13 — Identificar a origem real do roteador do site

A árvore `main` dos repositórios `Cotativa/cotativa-admin` e `Cotativa/cotativa-platform` **não contém `index.php` na raiz**, e nenhum commit associado diretamente a esse caminho foi encontrado nas consultas de histórico. A página pública `https://cotativa.com/`, `/contato/` e páginas de segmentos podem ser abertas, mas **HTTP não permite recuperar o PHP que processou essas rotas**. Reescrever esse arquivo sem inspecioná-lo poderia quebrar SEO, conteúdo dinâmico, segurança do formulário ou URL amigável.

Existe agora um diagnóstico de origem **sem exportação de código**, em `scripts/router_source_inspection.php`. É um script público e independente, restrito a **CLI** (HTTP recebe 404); não executa nem inclui `index.php`, não chama MySQL, SMTP, rede, worker ou deploy e **não grava arquivos**. O script lê até 2 MiB de `index.php` e 256 KiB de `.htaccess` da instalação, verificando:
- presença/legibilidade e SHA-256 do arquivo principal (útil para confrontar revisões sem expor seu conteúdo);
- sintaxe PHP do roteador por análise de tokens **sem executá-lo**;
- sinais estáticos de carregamento do bootstrap, renderização de templates, obtenção da URL, recebimento POST, CSRF e uso de segmentos/artigos/serviços;
- presença e características básicas das diretivas Apache (`RewriteEngine`, `RewriteRule`, `DirectoryIndex`), **sem imprimir as regras**.

**Como executar por SSH autorizado na raiz da Cotativa:** copiar somente o arquivo público para `scripts/router_source_inspection.php` e executar:

```bash
php scripts/router_source_inspection.php
```

O JSON de saída pode ser compartilhado para análise: contém apenas identificadores de verificações, flags e hashes. **Não cole o `index.php`, o `.htaccess`, senhas ou arquivos de configuração na conversa.** Um hash diferente não implica falha funcional; ele serve apenas para identificar a revisão presente. A marcação `php_parse: ok` não prova que as rotas funcionem; é preciso testar em homologação com um banco de teste e rotas selecionadas.

**Decisão pendente:** depois de comparar o relatório e, se autorizado, inspecionar em ambiente privado o código real do roteador, criar uma **versão fonte auditada** para o GitHub público com cobertura de rotas. Não inventar ou substituir o `index.php` em produção sem essa etapa. A eventual configuração principal `.htaccess` precisa de revisão de segurança separada e pode conter regras específicas da hospedagem.

## O que exatamente o diagnóstico verifica

| Item | Verificação | Limitação |
| --- | --- | --- |
| PHP CLI >= 8.3 | Versão do interpretador que executa o teste | Confirmar também o PHP Web-SAPI do domínio |
| ZIP, cURL+SSL, PDO MySQL, mbstring, OpenSSL e JSON | Extensões disponíveis no CLI | Extensões do PHP Web podem diferir |
| `config/app.php`, `config/database.php`, `storage/install.lock` | Arquivos existentes e legíveis | **Não** lê valores nem testa senha de MySQL |
| `admin/index.php` e `admin/app/deploy_center.php` | Instalação já existente | Não testa login, sessões, CSRF ou permissões do usuário |
| `storage/deploy/staging`, `storage/deploy/backups` e logs | Indicador de diretório pai gravável, sem criar pasta | Não substitui ensaio real de escrita na hospedagem |
| Conteúdo `data/*` | Conta quantos arquivos locais existem, sem ler bytes | Conteúdo pode estar no banco; fica `not-tested` |
| codeload GitHub (opcional) | Um ZIP público SHA-pinned, TLS e estrutura mínima | Não testa MySQL, deploy, web HTTP ou cota real da HostGator |

### Passos após receber um relatório seguro

Somente em **homologação separada**: (a) testar leitura SQL `SELECT 1` com usuário de testes; (b) verificar conteúdo do banco de homologação ou dos arquivos de fallback; (c) confirmar o PHP usado pelo domínio; (d) simular backup/rollback com permissões reais; (e) confirmar conexão HTTPS e disco; (f) verificar que cron e SMTP continuam desabilitados durante a homologação.

A avaliação com fatos da hospedagem ainda não foi executada nesta etapa, pois não há acesso confirmado à HostGator nesta conversa. **Não ativar `deploy/release.json`, trocar origem, rodar worker ou publicar as 20 imagens hero ainda pendentes.**

## Referências operacionais HostGator

- Acesso SSH por plano: https://suporte.hostgator.com.br/hc/pt-br/articles/30814927583379-Como-habilitar-o-acesso-SSH-no-plano-de-hospedagem
- Conexão SSH: https://suporte.hostgator.com.br/hc/pt-br/articles/30812824748051-Como-acessar-um-servidor-via-SSH
- Gerenciador MultiPHP: https://suporte.hostgator.com.br/hc/pt-br/articles/30807998885395-Como-alterar-a-vers%C3%A3o-do-PHP-na-hospedagem
