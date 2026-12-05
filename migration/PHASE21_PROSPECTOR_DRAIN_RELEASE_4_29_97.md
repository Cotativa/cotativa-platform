# Cotativa 4.29.97 — Drenagem do Prospector e controle de migração

A Peneira aprova até 12 empresas por ciclo enquanto o Diagnóstico processava apenas 2, criando acúmulo quando novas buscas continuam chegando.

## Alteração

- O lote de diagnóstico continua em 2 por ciclo com fila pequena. Com 8+ pendências aprovadas sobe para 3; com 25+ sobe para 4, respeitando teto absoluto de 5.
- Cada ciclo respeita orçamento de 50 segundos entre diagnósticos, configurável de 15 a 90 s; itens não iniciados ficam pendentes.
- O Caçador pausa **novas buscas automáticas** quando existem pelo menos 40 diagnósticos aprovados pendentes; buscas manuais são preservadas; volta quando a fila diminui.
- Telemetria por ciclo: `batch_limit`, `pending_before`, `pending_after`, `deferred`.
- O cron central continua processando Peneira, Diagnóstico, Mail Intelligence, Guardião, Aproximação e fila aprovada.

## Regras de envio preservadas

Nenhuma fila SMTP é criada por um diagnóstico isolado. Para enviar, o sistema exige campanha liberada, guardião não pausado pelo provedor, reputação e cotas válidas, caixa de e-mail realmente confirmada por verificação profissional, rascunho aprovado, supressão verificada e remetente habilitado. Rejeita `@bol.com.br` e `@hotmail.com`.

**A release não ativa automaticamente `prospector_pipeline_outreach_enabled` nem remove a pausa de segurança `prospector_email_safety_paused`.** Liberar SMTP sem aprovação do provedor pode suspender novamente as contas.

## Compatibilidade

- App 4.29.97, schema 4.29.96 (sem DDL neste patch), min_version 4.29.94.
- Schema e app version separados; correções apenas de código não repetem migrações grandes do MySQL.
- Manifesto público de 326+ arquivos, pinned a SHA verificado, exclui credenciais, `storage/`, `config/`, `.htaccess` e WebP de terceiros.
- Deploy final na HostGator sempre é feito pelo usuário via Deploy Center depois do preflight.

## Homologação

Conferir os logs `PROSPECTOR_AUTOPILOT_WORKER_CYCLE` e `PROSPECTOR_DIAGNOSIS_WORKER_CYCLE`, especialmente `pending_before` e `pending_after`. Verificar o estado de `prospector_pipeline_outreach_enabled`, `prospector_email_safety_paused`, o validador Verifalia e os remetentes antes de qualquer ativação de envio. Não liberar campanhas apenas porque há diagnósticos pendentes.
