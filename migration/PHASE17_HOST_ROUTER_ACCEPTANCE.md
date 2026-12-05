# Cotativa — Etapa 16/17: controlador real revisado e rewrite HostGator

**Estado:** PR de código e homologação; **não é uma autorização de produção**. Não alterar a origem do Deploy Center, não emitir `deploy/release.json` e não executar deploy automático nesta etapa.

## Evidências recebidas do operador

- `public_html/index.php`: SHA-256 `921b56134e925c4640d35e60bafac7287f7ad157a123b78986032f21053d87bf` (6.571 bytes).
- `public_html/.htaccess`: SHA-256 `07bb1e91431297a8fb40452f115fb6cf2e845b9f40770a2996e2c0c9e466ec41` (2.420 bytes).
- Configuração cPanel informada: domínio `cotativa.com`, handler `ea-php85` (PHP 8.5); o PHP Web-SAPI efetivo ainda precisa de diagnóstico autenticado.
- Os arquivos enviados não contêm `config/app.php`, banco, segredos, arquivos de mídia ou configuração de e-mail.

## Alteração mínima do front controller

O `index.php` agora versionado é derivado do arquivo fornecido, **não foi reconstruído a partir de URLs públicas**. O POST do contato, mensagens de validação, sessão/CSRF consumidos via `app/bootstrap.php` e `app/helpers.php`, textos legais e renderização das páginas foram preservados.

**Única alteração funcional intencional:** a resolução `$services[$route]` passa a ocorrer **depois** das rotas fixas, conteúdos, segmentos e páginas legais, e somente para slug simples (sem `/`). Com isso um serviço fictício chamado `contato`, `sobre`, `cases` ou `politica-de-privacidade` não sobrepõe a rota fixa.

Teste sintético: `php tests/site_root_router_smoke.php` executa o **index.php real versionado** em sandbox temporário, com `app/bootstrap.php` fictício e **sem banco, e-mail ou internet**. Verifica rotas esperadas, prioridades, 404 e rejeição de POST inválido no contato. O CI executa o teste em PHP 8.3 e 8.5; nenhum teste valida a entrega SMTP.

## Correção recomendada para o `.htaccess` instalado — NÃO APLICADA

No arquivo fornecido, a exceção para arquivos/diretórios reais com `[END]` está antes da regra que remove `/index.php`. Como o arquivo `index.php` existe, o redirecionamento para `/` fica inacessível no fluxo normal.

Após **backup e homologação Apache/LSAPI**, mover **apenas** estas duas linhas:

```apache
# Remove index.php da URL pública (ANTES do bypass de arquivos reais).
RewriteCond %{THE_REQUEST} \\s/+index\\.php(?:[?\\s]) [NC]
RewriteRule ^index\\.php$ / [R=301,L]
```

para imediatamente **antes** do bloco:

```apache
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteRule ^ - [END]
```

Conservar o restante do arquivo (HTTPS/canônico, sitemap, negação de diretórios internos, headers, cache, redirecionamento legado e trecho **gerado pelo cPanel** para `ea-php85`) sem mudança nesta revisão. Um arquivo `.htaccess` completo **não** foi adicionado ao GitHub nem à allowlist do deploy, justamente para não substituir configurações particulares da hospedagem.

## Testes na homologação

1. Fazer backup e snapshot de banco/arquivos antes de tocar no host.
2. Conferir **PHP Web 8.5**, extensões ZipArchive/cURL/PDO MySQL, permissões de staging/backup e leitura SQL, sem gravar no banco.
3. Testar home, `/solucoes/`, serviço real, `/segmentos/`, categoria, segmento, `/conteudos/`, artigo, `/cases/`, `/sobre/`, `/contato/`, privacidade, termos e 404 HTTP real.
4. Testar `/index.php` → `/` com status 301, query string, `http://`, `www`, sitemap dinâmico, diretórios internos negados, recursos e `/admin/`.
5. Testar o contato com **caixa controlada**, sessão, CSRF, honeypot e POST/redirect 303, sem e-mails externos.
6. Testar One-Click **apenas em homologação**: ZIP público fixado em SHA, escrita incremental, backup e rollback após falha parcial.
7. **Não ativar SMTP de prospecção, cron, workers ou filas** pela troca do código.
8. Resolver as **20 WebP hero** com evidência de direitos ou procedimento formal de exclusão testado antes de qualquer release completa.

## Restrições e resultado

O novo `index.php` pode entrar no código público após CI, mas isso **não altera** a origem da instalação nem prova equivalência do PHP/Apache reais. O `.htaccess` é uma proposta de ajuste manual e controlado em staging, **não foi aplicado**.

Não criar uma release pública completa enquanto os gates de mídia, direitos, banco e rollback permanecerem abertos. A operação real da HostGator segue inalterada.
