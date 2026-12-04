<?php

declare(strict_types=1);

/**
 * Marketing → Google Ads, fase P0: integração segura e indicadores reais.
 * Os relatórios não fazem alterações nas campanhas.
 */
function adm_view_google_ads(): void
{
    adm_ads_require_admin();

    // Feature remains OFF after deploy. Only an authenticated administrator
    // can explicitly activate the Enriaquece-only read-only pilot.
    if (!adm_ads_pilot_enabled()) {
        ?>
        <section class="panel">
          <div class="panel-head">
            <div><span class="eyebrow">Cotativa Marketing Intelligence · Homologação controlada</span>
              <h2>Google Ads — módulo instalado, piloto desativado</h2>
            </div>
            <span class="pill off">Desativado</span>
          </div>
          <p class="muted">O Google Ads Intelligence está disponível no Admin, mas permanece isolado até ativação manual. Ao ativar, somente administradores poderão configurar a conta piloto Enriaquece. Não serão alterados anúncios, orçamento ou campanhas.</p>
          <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>"
                onsubmit="return confirm('Ativar a homologação somente leitura da Enriaquece?')">
            <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
            <input type="hidden" name="action" value="google_ads_enable_pilot">
            <button type="submit" class="btn primary">Ativar piloto Enriaquece</button>
          </form>
        </section>
        <?php
        return;
    }

    $cfg = adm_ads_config();
    $secrets = adm_ads_secrets();
    $clientId = (string)($cfg['client_id'] ?? '');
    $configured = $clientId !== '' && !empty($secrets['client_secret']);
    $connected = $configured && !empty($secrets['refresh_token']);
    $pilotId = (string)($cfg['pilot_customer_id'] ?? '');
    $pilotManagerId = (string)($cfg['pilot_login_customer_id'] ?? '');
    $pilotReady = $pilotId !== '';
    $accounts = adm_ads_accounts();
    $leafAccounts = array_values(array_filter($accounts, static fn(array $a): bool => !(bool)$a['is_manager']));
    $selected = trim((string)($_GET['customer'] ?? ''));
    $days = adm_ads_days($_GET['days'] ?? 30);
    $account = null;
    $report = null;
    $reportError = null;
    if ($selected !== '' && $connected) {
        try {
            $account = adm_ads_selected_account($selected);
            $report = adm_ads_campaign_report($selected, $days);
        } catch (Throwable $e) {
            $reportError = $e->getMessage();
        }
    }
    ?>
    <section class="panel" style="margin-bottom:18px">
      <div class="panel-head">
        <div>
          <span class="eyebrow">Cotativa Marketing Intelligence · Fase P0 · Piloto Enriaquece</span>
          <h2>Google Ads — contas e campanhas</h2>
          <p class="muted">Acompanhamento de contas autorizadas, exclusivamente em modo leitura. Nenhuma campanha é alterada por este módulo.</p>
        </div>
        <span class="pill <?= $connected ? 'on' : 'off' ?>"><?= $connected ? 'OAuth conectado' : 'Aguardando conexão' ?></span>
      </div>
      <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>" style="margin:12px 0 18px"
            onsubmit="return confirm('Desativar o piloto Google Ads? As credenciais continuarão armazenadas, mas nenhuma nova consulta será permitida.')">
        <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
        <input type="hidden" name="action" value="google_ads_disable_pilot">
        <button class="btn" type="submit">Desativar piloto</button>
      </form>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-top:12px">
        <div class="panel" style="padding:14px;margin:0">
          <span class="eyebrow">Contas identificadas</span>
          <h2><?= count($leafAccounts) ?></h2>
          <small class="muted">Homologação exclusiva da Enriaquece</small>
        </div>
        <div class="panel" style="padding:14px;margin:0">
          <span class="eyebrow">Modo de acesso</span>
          <h2>Leitura</h2>
          <small class="muted">Sem operações de criação, pausa ou mudança de orçamento</small>
        </div>
        <div class="panel" style="padding:14px;margin:0">
          <span class="eyebrow">Última descoberta</span>
          <h2 style="font-size:18px"><?= adm_e((string)($cfg['last_discovery_at'] ?? 'Não realizada')) ?></h2>
          <small class="muted">Atualização da lista apenas sob comando</small>
        </div>
      </div>
    </section>

    <section class="panel" style="margin-bottom:18px">
      <div class="panel-head">
        <div><span class="eyebrow">Integração oficial Google</span><h2>Conexão e permissões</h2></div>
      </div>
      <p class="muted">Este teste é restrito à Enriaquece Business AI (Explorer). Configure o ID da conta anunciante Enriaquece; as outras contas da Cotativa não serão consultadas neste piloto.</p>
      <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>" autocomplete="off" style="margin-bottom:18px">
        <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
        <input type="hidden" name="action" value="google_ads_save_pilot">
        <div class="field-grid">
          <label><span>ID da conta Google Ads Enriaquece (10 dígitos)</span>
            <input name="pilot_customer_id" value="<?= adm_e($pilotId) ?>" placeholder="123-456-7890" required inputmode="numeric" maxlength="12">
          </label>
          <label><span>ID da conta administradora (MCC), somente se o acesso passar pela MCC</span>
            <input name="pilot_login_customer_id" value="<?= adm_e($pilotManagerId) ?>" placeholder="Opcional · 123-456-7890" inputmode="numeric" maxlength="12">
          </label>
        </div>
        <button class="btn" type="submit">Definir conta piloto</button>
      </form>
      <p class="muted">Use um cliente OAuth do projeto Google Cloud aprovado com acesso Explorer ou superior. O Client Secret é criptografado e nunca será exibido novamente.</p>
      <p class="muted"><strong>Redirect URI para autorizar no Google Cloud:</strong>
        <code style="overflow-wrap:anywhere"><?= adm_e(adm_ads_redirect_uri()) ?></code>
      </p>
      <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>" autocomplete="off" style="margin-bottom:12px">
        <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
        <input type="hidden" name="action" value="google_ads_save_credentials">
        <div class="field-grid">
          <label><span>Google OAuth Client ID</span>
            <input name="client_id" value="<?= adm_e($clientId) ?>" placeholder="...apps.googleusercontent.com" required maxlength="250" autocomplete="off">
          </label>
          <label><span>Google OAuth Client Secret <?= $configured ? '(preenchimento opcional)' : '' ?></span>
            <input name="client_secret" type="password" value="" placeholder="<?= $configured ? 'Deixe vazio para manter o existente' : 'Cole a credencial privada aqui' ?>" <?= $configured ? '' : 'required' ?> autocomplete="new-password">
          </label>
        </div>
        <button class="btn" type="submit">Salvar credenciais</button>
      </form>
      <?php if ($configured): ?>
        <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
          <?php if (!$connected && $pilotReady): ?>
            <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>">
              <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
              <input type="hidden" name="action" value="google_ads_connect">
              <button class="btn primary" type="submit">Conectar conta Google via OAuth</button>
            </form>
          <?php elseif ($connected): ?>
            <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>">
              <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
              <input type="hidden" name="action" value="google_ads_discover">
              <button class="btn primary" type="submit">Consultar conta piloto Enriaquece</button>
            </form>
            <form method="post" action="<?= adm_e(adm_url('google-ads')) ?>" onsubmit="return confirm('Desconectar o Google Ads e limpar a lista e o cache local?')">
              <input type="hidden" name="csrf" value="<?= adm_e(adm_csrf()) ?>">
              <input type="hidden" name="action" value="google_ads_disconnect">
              <button class="btn" type="submit">Desconectar</button>
            </form>
          <?php endif; ?>
          <?php if (!$pilotReady): ?><p class="muted">Defina primeiro a conta piloto da Enriaquece para habilitar a autorização.</p><?php endif; ?>
        </div>
      <?php endif; ?>
      <p class="muted" style="margin-top:12px"><small>Este OAuth é separado das integrações Analytics, Search Console e do identificador AW usado nas conversões. A consulta é bloqueada para qualquer conta diferente do ID piloto configurado.</small></p>
    </section>

    <?php if ($connected): ?>
    <section class="panel">
      <div class="panel-head">
        <div><span class="eyebrow">Performance de mídia paga</span><h2>Relatório por cliente</h2></div>
      </div>
      <?php if (!$leafAccounts): ?>
        <p class="muted">Ainda não há dados da conta piloto. Clique em <strong>Consultar conta piloto Enriaquece</strong> acima.</p>
      <?php else: ?>
        <form method="get" action="/admin/" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin-bottom:18px">
          <input type="hidden" name="page" value="google-ads">
          <label style="min-width:220px;flex:2"><span>Cliente / conta</span>
            <select name="customer" required>
              <option value="">Selecione uma conta</option>
              <?php foreach ($leafAccounts as $item): ?>
                <option value="<?= adm_e((string)$item['customer_id']) ?>" <?= $selected === (string)$item['customer_id'] ? 'selected' : '' ?>><?= adm_e((string)$item['descriptive_name']) ?> · <?= adm_e((string)$item['customer_id']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label style="min-width:145px"><span>Período</span>
            <select name="days">
              <option value="7" <?= $days === 7 ? 'selected' : '' ?>>Últimos 7 dias</option>
              <option value="30" <?= $days === 30 ? 'selected' : '' ?>>Últimos 30 dias</option>
            </select>
          </label>
          <button class="btn primary" type="submit">Consultar campanhas</button>
        </form>
        <?php if ($reportError !== null): ?>
          <div class="flash error"><?= adm_e($reportError) ?></div>
        <?php elseif ($report !== null && $account !== null):
          $campaigns = [];
          $totals = ['impressions' => 0, 'clicks' => 0, 'cost' => 0.0, 'conversions' => 0.0];
          foreach ($report['rows'] as $row) {
              $metrics = (array)($row['metrics'] ?? []);
              $c = (array)($row['campaign'] ?? []);
              $v = [
                  'id' => (string)($c['id'] ?? ''),
                  'name' => (string)($c['name'] ?? 'Campanha sem nome'),
                  'status' => (string)($c['status'] ?? ''),
                  'impressions' => (int)($metrics['impressions'] ?? 0),
                  'clicks' => (int)($metrics['clicks'] ?? 0),
                  'cost' => ((float)($metrics['costMicros'] ?? 0)) / 1000000,
                  'conversions' => (float)($metrics['conversions'] ?? 0)
              ];
              foreach ($totals as $k => $ignored) $totals[$k] += $v[$k];
              $campaigns[] = $v;
          }
          usort($campaigns, static fn(array $a, array $b): int => $b['cost'] <=> $a['cost']);
          $currency = (string)($account['currency_code'] ?: 'BRL');
          $money = static fn(float $v): string => $currency . ' ' . number_format($v, 2, ',', '.');
          $cpa = $totals['conversions'] > 0 ? $totals['cost'] / $totals['conversions'] : null;
          $ctr = $totals['impressions'] > 0 ? 100 * $totals['clicks'] / $totals['impressions'] : 0;
          $cvr = $totals['clicks'] > 0 ? 100 * $totals['conversions'] / $totals['clicks'] : 0;
        ?>
          <div style="margin-bottom:14px">
            <strong><?= adm_e((string)$account['descriptive_name']) ?></strong>
            <span class="muted"> · <?= adm_e((string)$account['customer_id']) ?> · <?= adm_e($currency) ?> · <?= adm_e((string)$account['time_zone']) ?></span>
            <p class="muted"><small>Dados consultados em <?= adm_e((string)$report['fetched_at']) ?> · cache máximo de 15 minutos. Conversões são as métricas reportadas pelo Google Ads, não vendas confirmadas.</small></p>
          </div>
          <?php if (count($campaigns) >= 1000): ?>
            <div class="flash error">A consulta retornou 1.000 campanhas (limite desta fase). Os totais podem estar incompletos.</div>
          <?php endif; ?>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px">
            <?php foreach ([
                ['Investimento', $money($totals['cost'])],
                ['Cliques', number_format($totals['clicks'], 0, ',', '.')],
                ['Impressões', number_format($totals['impressions'], 0, ',', '.')],
                ['Conversões', number_format($totals['conversions'], 2, ',', '.')],
                ['Custo / conversão', $cpa !== null ? $money($cpa) : '—'],
                ['CTR', number_format($ctr, 2, ',', '.') . '%'],
                ['Taxa de conversão', number_format($cvr, 2, ',', '.') . '%']
            ] as [$label, $value]): ?>
              <div class="panel" style="margin:0;padding:14px">
                <span class="eyebrow"><?= adm_e($label) ?></span>
                <h2 style="font-size:19px"><?= adm_e($value) ?></h2>
              </div>
            <?php endforeach; ?>
          </div>
          <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse">
              <thead><tr>
                <th style="text-align:left;padding:12px">Campanha</th>
                <th style="text-align:left;padding:12px">Status</th>
                <th style="text-align:right;padding:12px">Custo</th>
                <th style="text-align:right;padding:12px">Cliques</th>
                <th style="text-align:right;padding:12px">Conv.</th>
                <th style="text-align:right;padding:12px">CPA</th>
              </tr></thead>
              <tbody>
              <?php foreach ($campaigns as $campaign): ?>
                <tr style="border-top:1px solid rgba(127,127,127,.15)">
                  <td style="padding:12px"><?= adm_e($campaign['name']) ?></td>
                  <td style="padding:12px"><?= adm_e($campaign['status']) ?></td>
                  <td style="text-align:right;padding:12px"><?= adm_e($money($campaign['cost'])) ?></td>
                  <td style="text-align:right;padding:12px"><?= number_format($campaign['clicks'], 0, ',', '.') ?></td>
                  <td style="text-align:right;padding:12px"><?= number_format($campaign['conversions'], 2, ',', '.') ?></td>
                  <td style="text-align:right;padding:12px"><?= $campaign['conversions'] > 0 ? adm_e($money($campaign['cost'] / $campaign['conversions'])) : '—' ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$campaigns): ?>
                <tr><td colspan="6" class="muted" style="padding:12px">Nenhuma campanha com dados para o período selecionado.</td></tr>
              <?php endif; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php
}
