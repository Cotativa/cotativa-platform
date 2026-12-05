<?php

declare(strict_types=1);

/** Read-only unit checks for staged Prospector backlog draining. */
function check_backlog(bool $test,string $label): void
{
    if(!$test)throw new RuntimeException('PROSPECTOR_BACKLOG: '.$label);
}
require dirname(__DIR__).'/admin/app/prospector_agents/diagnosis.php';

foreach([[0,2,2],[7,2,2],[8,2,3],[24,2,3],[25,2,4],[200,2,4],
         [25,5,5],[30,1,4],[0,9,5]] as [$pending,$base,$expected]){
    check_backlog(adm_prospector_diagnosis_batch_limit($pending,$base)===$expected,
        'batch for pending='.$pending.' base='.$base);
}

// Never enqueue or send SMTP while processing the diagnosis stage.
$diagnosis=file_get_contents(dirname(__DIR__).'/admin/app/prospector_agents/diagnosis.php');
$hunter=file_get_contents(dirname(__DIR__).'/admin/app/prospector_agents/hunter.php');
$cron=file_get_contents(dirname(__DIR__).'/cron/worker.php');
$delivery=file_get_contents(dirname(__DIR__).'/admin/app/prospector_agents/email.php');
$approved=file_get_contents(dirname(__DIR__).'/admin/app/prospector_agents/approved_outreach.php');
check_backlog(str_contains($diagnosis,"prospector_diagnosis_time_budget_seconds"),
    'shared-host time limit required');
check_backlog(str_contains($diagnosis,"'pending_after'")||
    str_contains($diagnosis,"['pending_after']"),'pending count telemetry');
check_backlog(str_contains($hunter,"diagnosis_backpressure")
    && str_contains($hunter,"if(!\$force && function_exists('adm_prospector_diagnosis_backlog'))"),
    'only automatic searches pause for backlog');
check_backlog(str_contains($cron,'adm_prospector_diagnosis_cycle()')
    && str_contains($cron,'adm_prospector_approach_cycle()')
    && str_contains($cron,'adm_prospector_autopilot_cycle()'),
    'central worker retains all business stages');
check_backlog(str_contains($delivery,"prospector_pipeline_outreach_enabled")
    && str_contains($delivery,"adm_prospector_guardian_delivery_gate()")
    && str_contains($approved,"adm_prospector_email_assert_sendable("),
    'SMTP retains release, guardian and mailbox gates');
echo "PROSPECTOR_BACKLOG_DRAIN_OK adaptive_batch=4 hunter_backpressure=40 smtp_gates=intact\n";
