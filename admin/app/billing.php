<?php
/*
 * Cotativa Admin - Emergency Billing Recovery
 * Purpose: restore Admin access after billing parser failure.
 * This file is intentionally conservative and temporary.
 */

function adm_billing_money($value)
{
    return 'R$ ' . number_format((float)$value, 2, ',', '.');
}

function adm_billing_status($status)
{
    $map = array(
        'open' => 'Em aberto',
        'due_soon' => 'Vence em breve',
        'overdue' => 'Vencido',
        'partial' => 'Parcial',
        'paid' => 'Pago',
        'cancelled' => 'Cancelado'
    );
    return isset($map[$status]) ? $map[$status] : ucfirst((string)$status);
}

function adm_billing_dashboard()
{
    return array(
        'sum' => array(
            'open' => 0,
            'overdue' => 0,
            'paid_month' => 0,
            'due_3d' => 0,
            'clients' => 0,
            'charges' => 0
        ),
        'charges' => array(),
        'clients' => array(),
        'payments' => array(),
        'trend' => array()
    );
}

function adm_billing_handle_post($action)
{
    throw new RuntimeException('Financeiro temporariamente em modo de recuperacao. Nenhum dado foi alterado.');
}

function adm_view_billing()
{
    echo '<div class="billing-shell">';
    echo '<section class="panel billing-bridge-panel">';
    echo '<div class="panel-head"><div>';
    echo '<span class="eyebrow">COTATIVA BILLING</span>';
    echo '<h2>Acesso seguro ao Finance Lab</h2>';
    echo '</div><span class="pill on">Financeiro ativo</span></div>';
    echo '<p>O Faturamento Premium permanece como uma ponte de seguranca dentro do Admin.</p>';
    echo '<p>Clientes, contratos, cobrancas, pagamentos, recibos e alertas estao ativos no Finance Lab.</p>';
    echo '<p>Nenhum dado financeiro e apagado ao acessar esta tela.</p>';
    echo '<div class="form-actions billing-bridge-actions">';
    echo '<a class="btn primary" href="/admin/billing-lab.php">Abrir Finance Lab</a>';
    echo '<a class="btn ghost" href="/admin/?page=deploy-center">Abrir Deploy Center</a>';
    echo '</div>';
    echo '</section>';
    echo '</div>';
}
