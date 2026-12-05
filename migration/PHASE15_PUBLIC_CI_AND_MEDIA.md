# Cotativa — Etapa 15: CI público ampliado e mídia não redistribuída
Auditoria das árvores `main` em 04/12/2026. **Sem acesso a produção.**

## Workflows em cada repositório

| Repositório | Arquivos .github/workflows |
|---|---:|
| `Cotativa/cotativa-admin` (privado) | 31 |
| `Cotativa/cotativa-platform` (público) | 1 pipeline matricial |
| `Cotativa/cotativa-overture-worker` (público) | 7 |

Os 31 fluxos privados **não precisam necessariamente virar 31 workflows públicos**. A pipeline pública pode agregar testes idênticos e seguros em poucos jobs. A economia depende de **desligar gatilhos privados redundantes** depois de confirmar cobertura e homologação; apenas copiar os testes não elimina minutos de execução no privado.

### Estratégia aplicada

No CI público, os jobs PHP 8.3 e PHP 8.5 já executavam os testes de implantação e dez contratos isolados de Finance, Google Ads, Prospector, CRM e IA incorporados na Etapa 14. Esta etapa inclui ainda **nove testes PHP** com mocks/dados sintéticos:
- Prospector: execução assistida, origem do histórico de envio, assíncrono, inicialização AJAX e limites de e-mail;
- Finance e Diagnóstico: teste de configuração SMTP sem enviar, guarda de retentativa, organização do painel e histórico/exports.

Também foram adicionados **seis testes Node** de interface e simulação, sem navegador remoto ou credenciais:
- Gastos: calendário e navegação mensal;
- Dot Office: simulação, engine 2 e engine 3;
- Prospector: indicadores do Caçador com dados sintéticos.

A pipeline mantém permissões `contents: read`, não injeta segredos nem executa conexões reais com o host. Cada teste deve falhar no PR se a fonte pública mudar e não cumprir o contrato.

**Ajustes encontrados no primeiro CI do PR #15:** o teste original de Dot Office Engine 3 exigia `deploy/release.json` — arquivo deliberadamente ausente no repositório público. Foi criado `scripts/dot-office-engine3-public-smoke.mjs` que verifica plano, comportamento, render e segurança sem criar nem simular release. O teste de markup de recuperação SMTP tinha as aspas escapadas incorretamente nas asserções (o código da página usa strings PHP com aspas duplas normais); o teste foi corrigido sem mexer no comportamento do formulário. Um teste do Prospector tinha interpolação PHP acidental de `$email` no texto de prova; escapamos essa variável para eliminar warning. Outro teste de histórico/financeiro ainda exigia a legenda antiga de recuperação de fila; a asserção agora verifica o texto atual e o controle real de consentimento, preservando o comportamento. Esses ajustes são limitados a testes, não implantam ou enviam mensagens.

### O que continua privado ou requer decisão separada

- `radar-video-factory.yml`: renderização comercial com recursos/inputs de clientes. **Não migrar para Actions público** como execução de trabalho de clientes.
- `site-intelligence.yml`: execução operacional que pode acessar URLs de clientes; mover somente contratos sintéticos, não processos comerciais.
- `hyperframes-smoke.yml` e `revideo-smoke.yml`: ficaram manuais na origem privada; motores/ferramentas públicas já existem no worker público, mas isso não autoriza cargas reais de clientes.
- `php-lint.yml`: workflow grande com testes adicionais; consolidar contratos sintéticos por grupos. Não alegar paridade integral só porque um conjunto passou.
- `deploy-center-guard.yml`: referências a `secrets.*` foram detectadas no workflow. Sem copiar tokens/segredos para os públicos.
- Demais guards do Admin: comparar teste a teste e classificar suas dependências antes de migrar ou desabilitar. Um arquivo de teste com nome `smoke` não garante isolamento.
- Todos os gatilhos privados permanecem inalterados nesta PR; a redução real de consumo privado exige revisão explícita de seu desligamento para não perder verificações.

## 20 WebP hero — decisão de publicação

O inventário público registra **20 imagens hero ausentes**, com `pending_rights_review`. Elas estão presentes apenas na árvore privada. A função `cotativa_service_hero_asset()` já protege a publicação de referências inválidas e `templates/service.php` usa ilustração HTML/CSS `service-hero-orbit` quando a imagem não está instalada.

**As regras continuam estritas:**
- Não copiar ou publicar os 20 WebP sem comprovação dos direitos ou geração/licenciamento de substitutos.
- Não marcar como `reviewed_and_approved` sem prova real.
- Não remover itens do inventário para artificialmente tornar o manifesto válido.
- Para upgrade de instalação existente, arquivos privados já instalados no host **não são removidos** por essa simulação; a auditoria `public_upgrade_rehearsal.py` pode avaliar o código sem essas mídias, mas não ativa a release.
- Para uma **release pública completa**, precisamos decidir se (a) haverá arquivos com direitos demonstrados, (b) haverá substitutos próprios, ou (c) uma especificação formal de pacote sem mídias — ainda não autorizada nem implementada.

## Fechamento operacional

O próximo bloqueio não é mais um teste PHP de desenvolvimento: é **confrontar `index.php` e `.htaccess` reais da HostGator**, revisar e provar as rotas/POST e depois usar homologação com dados de teste, backup e rollback. O diagnóstico CLI `scripts/router_source_inspection.php` já está disponível. Banco de produção, SMTP, worker, cron, origem do deploy e o site online não foram alterados por esta etapa.
