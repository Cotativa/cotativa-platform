# Cotativa — release 4.29.96 (auditoria técnica)

## Escopo

Versão de segurança/estabilidade, sem mudanças de marca ou telas públicas. Incorpora os PRs #23 e #27.

- A-01: executor SiteOne e Radar Video Factory com integrações próprias, independentes da origem do Deploy Center. Os runners NÃO recebem o token do repositório de distribuição. Nenhuma conexão antiga é migrada automaticamente.
- A-02: migrações MySQL com marcador de versão, lock de concorrência e login administrativo antes da primeira DDL. Na primeira autenticação após atualizar, as migrações pendentes poderão ser aplicadas **uma vez**.
- A-04: limita análise Site Intelligence a HTTP/HTTPS em 80/443, IPs públicos A/AAAA verificados e endereço fixado no cURL; cada redirect passa por nova verificação.
- A-05: criptografia com chave ausente/curta falha fechada; a chave existente não é rotacionada.
- A-06: healthcheck com módulos críticos, schema/worker e versão em disco em modo somente leitura. SMTP/cron/terceiros permanecem **não homologados** sem testes reais.
- A-08: empresas com destinatários de prospecção em `@bol.com.br` ou `@hotmail.com` são excluídas também antes da análise de IA; a guarda final e a fila da 4.29.95 permanecem.
- Nenhum dado de cliente, arquivo de configuração, fila, SMTP, worker ou mídia local é apagado pelo manifesto.

## Compatibilidade

- `version=4.29.96`
- `min_version=4.29.94` — instalações 4.29.94 ou 4.29.95 podem receber o pacote completo pelo mesmo Deploy Center já instalado.
- Repositório público `Cotativa/cotativa-platform`, branch `main`, manifesto `deploy/release.json` em commit separado e apontando para SHA de código imutável.
- A fonte pública preserva a exclusão de `assets/img/heroes/`, `storage/`, `config/`, `.htaccess` e arquivos privados.

## Homologação no HostGator

1. Verificar a versão real instalada; não presumir instalação prévia da 4.29.95.
2. Deploy Center valida conteúdo, copia apenas arquivos alterados e gera backup de cada arquivo. Não instalar sem preflight e espaço de armazenamento.
3. Após atualização, a primeira autenticação do Admin aplica DDL pendente sob lock, podendo exigir tempo adicional.
4. Conferir versão, Prospector, Site Intelligence local, Finance Lab e heartbeat dos workers, todos **sem disparar e-mail de teste**. Observações em read-only.
5. A habilitação do SiteOne remoto e da Video Factory depende de cadastrar tokens **dedicados** nos respectivos painéis (Site Intelligence / Radar); até lá permanecem seguros em modo local/bloqueado, e o Deploy Center segue independente.
6. Se uma integração crítica falhar, avaliar backup/rollback e restaurar a integridade do servidor antes de prosseguir.

**Manifesto publicado NÃO executa deploy e NÃO certifica a HostGator.**
