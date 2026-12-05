# Cotativa — etapa 14: contrato público de rotas e convergência do código
Data da auditoria: 04/12/2026.

## Contagem real nas árvores Git `main`

| Origem | Arquivos Git rastreados |
|---|---:|
| `Cotativa/cotativa-platform` (público) | 435 antes desta revisão |
| `Cotativa/cotativa-admin` (privado) | 522 |
| Caminhos compartilhados | 404 |
| Com SHA Git idêntico | 395 |
| Caminhos compartilhados mas divergentes | 9 |
| Presentes apenas no privado | 118 |
| Presentes apenas no público | 31 |

Essas contagens são de **arquivos da árvore Git**, não de arquivos no servidor, e não incluem histórico privado ou conteúdo de MySQL. Os 118 arquivos privados exclusivos são **40 docs, 31 workflows, 21 assets, 20 testes, 4 storage placeholders, 1 manifesto privado e 1 documento de vídeo**. **Nenhum módulo PHP operacional exclusivo** apareceu nessa comparação — isso não significa que a instalação atual da HostGator seja idêntica à árvore privada.

## Divergências rastreadas e tratamento

| Arquivo | Diagnóstico | Decisão |
|---|---|---|
| `.gitignore` | Regras de proteção diferem por finalidade pública/privada | Conservar regras públicas |
| `README.md` | Instruções específicas da publicação pública | Conservar regras públicas |
| `admin/app/deploy_center.php` | Público tem transporte ZIP de commit fixo e pré-flight de upgrade que não estão no privado | Manter variação deliberada até homologação |
| `admin/assets/admin.js` | Pequena diferença de texto/interface do Deploy Center; revisitar somente com teste visual | Não copiar automaticamente do privado |
| `admin/index.php` | Público acrescenta configuração protegida da origem do Deploy Center | Manter por controle de segurança |
| `app/helpers.php` | Público usa adaptador de e-mail opcional `app/contact_mail_config.php` | Manter código público |
| `templates/service.php` | Público tem fallback visual para 20 hero WebP não redistribuídas | Manter fallback; não copiar as WebP privadas |
| `tests/deploy_incremental_smoke.php` | Contratos adicionais do pacote público | Preservar versão pública |
| `tests/quick_deploy_finance_mail_smoke.php` | Ajuste do teste do One-Click para origem pública | Preservar versão pública |

**Importante:** as diferenças de implementação de Deploy Center e front-end ainda requerem homologação na instância real; SHA diferente não é automaticamente um bug. A migração pública não pode sobrescrever mudanças da hospedagem sem verificar seu estado.

## Rotas conhecidas do código e das páginas públicas

Novo `app/site_route_contract.php`: resolve **sem efeitos colaterais**, com catálogos sintéticos, as páginas:
- `/`, `/solucoes/`, `/segmentos/`, `/conteudos/`, `/cases/`, `/sobre/`, `/contato/`
- `/<service-slug>/` em `$services`
- `/segmentos/<category-slug>/` e `/segmentos/<segment-slug>/`
- `/conteudos/<article-slug>/`
- `/politica-de-privacidade/`, `/termos-de-uso/` **somente como `host-data-required`**, porque o texto legal publicado não está versionado

O contrato não atende POST do formulário, não substitui `index.php`, não constrói documento legal, não executa banco nem chama `render()`. Endpoints como `/admin/`, `/assets/`, `/webhooks/`, `/diagnostico-site/`, `recibo.php`, `pagamento.php`, `site-intelligence-api.php` e caminhos PHP internos ficam **reservados** para o comportamento atual do servidor.

**Não adicionar automaticamente `index.php` ou `.htaccess` à release:** ambos estão fora das árvores Git atuais e o site público existente responde às rotas, mas seu código real não foi acessado. O diagnóstico somente-leitura `scripts/router_source_inspection.php` está pronto para inspecioná-los por SSH autorizado antes de substituição. Implementar roteador novo sem ver a fonte original não comprova compatibilidade de SEO, redirects, formulário, consentimento ou segurança.

## CI público ampliado

Além dos contratos anteriores, os runners de PHP 8.3 e 8.5 executam `tests/site_route_contract_smoke.php` e dez testes já presentes na origem pública, com mocks/fakes:
- Centro de e-mail do Finance Lab e caixas de entrada/saída
- Consulta Google Ads
- Readiness de entrega do Prospector
- Interesse/CRM Cotativa
- Deduplicação SEO por nicho
- Motor Site Intelligence local
- Vendas do diagnóstico
- Tratamento de erro da Meta
- Recuperação de IA

Esses testes não habilitam SMTP, workers ou jobs reais e não dependem de segredos. **Aumentar o CI público reduz a necessidade de rodar os testes correspondentes no privado, mas não migra automaticamente 31 workflows, nem autoriza execução comercial de clientes pelo GitHub Actions.**

## Bloqueios para completar a migração

1. **Front controller:** obter inspeção ou cópia revisada de `index.php` e `.htaccess` da instalação, sem publicar segredos, e comprovar compatibilidade das rotas/POST/SEO.
2. **20 hero WebP:** manter retidas por falta de prova de direitos ou substituí-las por mídias próprias autorizadas; jamais copiar só para baixar número de bloqueios.
3. **Homologação HostGator:** relatório PHP, testes com banco de homologação, staging, backup, rollback, consentimento e e-mail de teste; só então considerar `deploy/release.json` e origem pública de produção.
