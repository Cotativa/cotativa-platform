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

## Verificações externas que permanecem obrigatórias

1. Revisão humana de segredos, licenças e dependências: os scanners heurísticos não cobrem todas as formas de credencial nem certificam direitos.
2. Conferir bibliotecas opcionais de Composer e os motores de vídeo que dependem de Node (não copiar `node_modules` ou bancos para o pacote).
3. Homologar PHP 8.3/8.5 e extensão ZipArchive/cURL **na hospedagem**, com banco de testes e sem disparos SMTP.
4. Simular descarga de ZIP pelo codeload, staging, healthcheck, verificações de versão, lock, backups e rollback sob falhas.
5. Confirmar explicitamente a mudança da origem do Deploy Center e somente então habilitar a release.

**Critério:** nenhum `deploy/release.json` público será incluído enquanto qualquer mídia ou aprovação estiver pendente. O operador nunca deve trocar a configuração de produção só porque o código passou no CI.
