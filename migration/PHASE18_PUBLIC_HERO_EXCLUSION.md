# Cotativa — Etapa 18: publicação sem redistribuir as imagens hero não autorizadas

**Decisão técnica:** excluir do GitHub público, do ZIP e dos manifestos de release as 20 imagens WebP hero cujos direitos de redistribuição não foram verificados. **Esta exclusão NÃO aprova, licencia ou publica nenhuma dessas imagens.**

## O que muda

- O inventário mantém os **20 nomes, hashes Git e tamanhos originais** para rastreabilidade, mas marca `publication_status: excluded_from_public_release`.
- Cada exclusão registra exatamente: `reason: redistribution_rights_not_verified`, `scope: omit_from_public_git_and_release`, `fallback: service-hero-orbit`, `retain_installed_host_files: true`.
- `scripts/public_release_preflight.py` e `scripts/migration_assets_guard.py --release-check` passam a aceitar **somente** as ausências que satisfaçam este contrato e que comprovadamente não constem na árvore Git. Qualquer outro arquivo ausente continua bloqueado.
- Se uma imagem excluída for adicionada ao Git, tiver `kind`/localização inválidos, for alterada sua política ou o fallback deixar de existir, **a release volta a ser bloqueada**. Imagens não excluídas precisam continuar rastreadas, íntegras e com as provas já exigidas.
- O fallback `service-hero-orbit` já existente mostra o visual alternativo **apenas onde o WebP não está instalado**, evitando imagens quebradas. A instalação HostGator que já possui uma imagem local continua podendo mostrá-la sem copiá-la para o GitHub.
- A allowlist do Deploy Center **não contém exclusões remotas nem apagamentos genéricos**. O procedimento de implantação ainda deve conferir que as imagens existentes são mantidas. Não executar deploy automaticamente.

## O que não muda

- Sem publicar imagens, criar licenças, buscar substituições externas, modificar URLs de serviço ou falsificar autorizações.
- Sem `deploy/release.json` criado neste PR, sem mudar a origem do Deploy Center e sem modificar a produção.
- Sem usar o teste GitHub como substituto de comprovar PHP Web, banco, SMTP, Apache, WAF, backups e rollback na HostGator.

## Validação automatizada

```bash
python3 scripts/migration_assets_guard.py
python3 scripts/migration_assets_guard.py --release-check
python3 scripts/test_public_excluded_media_policy.py
python3 scripts/public_release_preflight.py --mode audit
python3 scripts/public_upgrade_rehearsal.py --assert
```

O teste sintético `test_public_excluded_media_policy.py` verifica: release gerada **sem** incluir o arquivo excluído e com manifesto SHA-pinned; rejeição de mídia ainda pendente, política falsa, classificação inválida, caminho errado e arquivo excluído indevidamente incluído no Git.

## Separação obrigatória de gates

`public_release_preflight.py` é um teste de **conteúdo publicável**. Caso exiba `ready: true`, isso significa apenas que o conjunto de arquivos elegíveis satisfaz as regras de publicação; **não comprova instalação, permissões, funcionamento ou autorização do servidor**. A saída inclui `host_homologated: false`.

A homologação do servidor continua obrigatória antes de qualquer manifesto distribuído para o Deploy Center: ambiente separado, backup de banco e arquivos, `/index.php` e regras Apache, leitura MySQL, formulário com caixa controlada, testes HTTP e rollback sob falha parcial. **O operador da Cotativa mantém a decisão final sobre a mudança de origem e o deploy de produção.**
