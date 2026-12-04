<?php

declare(strict_types=1);

/**
 * Regra de competência para mensalidades recorrentes 1/1:
 * - pagamento anterior ao primeiro dia da competência NÃO quita a competência futura;
 * - pagamento realizado na competência, mesmo que tenha sido vinculado por engano à próxima mensalidade,
 *   pertence ao mês em que foi recebido;
 * - pagamento tardio continua quitando a cobrança original à qual foi vinculado.
 *
 * Lançamentos avulsos e parcelamentos continuam usando o vínculo charge_id original.
 */

function finance_payment_sql_alias($alias)
{
    $alias=(string)$alias;
    if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/',$alias)){
        throw new InvalidArgumentException('Alias SQL financeiro invalido.');
    }
    return $alias;
}

function finance_payment_is_recurring_expr($chargeAlias='c')
{
    $c=finance_payment_sql_alias($chargeAlias);
    return "($c.contract_id IS NOT NULL AND $c.competency_id IS NOT NULL AND $c.category='Mensalidade' AND COALESCE($c.installment_count,1)=1)";
}

function finance_payment_effective_paid_sql($chargeAlias='c',$competencyAlias='cp')
{
    $c=finance_payment_sql_alias($chargeAlias);
    $cp=finance_payment_sql_alias($competencyAlias);
    $recurring=finance_payment_is_recurring_expr($c);

    $direct="COALESCE((
        SELECT SUM(ep.amount)
        FROM billing_payments ep
        WHERE ep.charge_id=$c.id
          AND DATE(ep.paid_at)>=$cp.competence_date
    ),0)";

    $sameMonthMislinked="COALESCE((
        SELECT SUM(mp.amount)
        FROM billing_payments mp
        JOIN billing_charges mc ON mc.id=mp.charge_id
        JOIN billing_competencies mcp ON mcp.id=mc.competency_id
        WHERE mc.client_id=$c.client_id
          AND mc.contract_id=$c.contract_id
          AND mc.id<>$c.id
          AND mc.category='Mensalidade'
          AND COALESCE(mc.installment_count,1)=1
          AND mcp.competence_date>$cp.competence_date
          AND DATE_FORMAT(mp.paid_at,'%Y-%m')=DATE_FORMAT($cp.competence_date,'%Y-%m')
    ),0)";

    $legacy="COALESCE((SELECT SUM(lp.amount) FROM billing_payments lp WHERE lp.charge_id=$c.id),0)";

    return "(CASE WHEN $recurring THEN ($direct+$sameMonthMislinked) ELSE $legacy END)";
}

function finance_payment_effective_last_paid_sql($chargeAlias='c',$competencyAlias='cp')
{
    $c=finance_payment_sql_alias($chargeAlias);
    $cp=finance_payment_sql_alias($competencyAlias);
    $recurring=finance_payment_is_recurring_expr($c);
    $sentinel="'1000-01-01 00:00:00'";

    $direct="COALESCE((
        SELECT MAX(ep.paid_at)
        FROM billing_payments ep
        WHERE ep.charge_id=$c.id
          AND DATE(ep.paid_at)>=$cp.competence_date
    ),$sentinel)";

    $sameMonthMislinked="COALESCE((
        SELECT MAX(mp.paid_at)
        FROM billing_payments mp
        JOIN billing_charges mc ON mc.id=mp.charge_id
        JOIN billing_competencies mcp ON mcp.id=mc.competency_id
        WHERE mc.client_id=$c.client_id
          AND mc.contract_id=$c.contract_id
          AND mc.id<>$c.id
          AND mc.category='Mensalidade'
          AND COALESCE(mc.installment_count,1)=1
          AND mcp.competence_date>$cp.competence_date
          AND DATE_FORMAT(mp.paid_at,'%Y-%m')=DATE_FORMAT($cp.competence_date,'%Y-%m')
    ),$sentinel)";

    $legacy="(SELECT MAX(lp.paid_at) FROM billing_payments lp WHERE lp.charge_id=$c.id)";

    return "(CASE WHEN $recurring
        THEN NULLIF(GREATEST($direct,$sameMonthMislinked),$sentinel)
        ELSE $legacy
    END)";
}

function finance_payment_validate_recurring_date(array $charge,$paidOn)
{
    $paidOn=trim((string)$paidOn);
    $competenceDate=trim((string)($charge['competence_date']??''));
    $isRecurring=!empty($charge['contract_id'])
        && !empty($charge['competency_id'])
        && (string)($charge['category']??'')==='Mensalidade'
        && (int)($charge['installment_count']??1)===1;

    if(!$isRecurring || $competenceDate==='') return;

    if($paidOn<$competenceDate){
        throw new RuntimeException(
            'A data do pagamento pertence a uma competencia anterior. '
            .'Para mensalidades, registre o recebimento na cobranca do mesmo mes.'
        );
    }
}
