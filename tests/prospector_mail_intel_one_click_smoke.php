<?php

declare(strict_types=1);

/** One-click full-run control: no MySQL, cron, SMTP or network required. */
$GLOBALS['settings']=[
 'prospector_mail_intel_enabled'=>true,
 'prospector_mail_intel_batch_size'=>25,
];
$GLOBALS['audits']=[];
$GLOBALS['role']='admin';
function adm_setting(string $name,mixed $default=null): mixed {
 return $GLOBALS['settings'][$name]??$default;
}
function adm_set_setting(string $name,mixed $value,string $type='string'): void {
 $GLOBALS['settings'][$name]=$value;
}
function adm_user(): array {return ['role'=>$GLOBALS['role']];}
function adm_audit(string $action,string $type,string $id,array $details=[]): void {
 $GLOBALS['audits'][]=[$action,$details];
}
function adm_table_exists(string $table): bool {return false;}
function adm_now(): string {return '2026-12-03 14:00:00';}
function check(bool $condition,string $why): void {if(!$condition)throw new RuntimeException($why);}

require dirname(__DIR__).'/admin/app/prospector_mail_intelligence.php';

check(adm_prospector_mail_intel_run_state()==='idle','New run must start idle');
$first=adm_prospector_mail_intel_control('start');
check($first['run_state']==='running','One click must persist running state');
check($first['enabled']===true,'Start must enable local analysis only');
check((string)adm_setting('prospector_mail_intel_run_started_at')==='2026-12-03 14:00:00','Missing start timestamp');
check((string)adm_setting('prospector_mail_intel_run_last_error','')==='','Start must clear old error');

$pause=adm_prospector_mail_intel_control('pause');
check($pause['run_state']==='paused','Pause must persist');
check(adm_prospector_mail_intel_worker_cycle()['reason']==='full_run_not_started',
 'Paused run must not process another batch');
$resume=adm_prospector_mail_intel_control('resume');
check($resume['run_state']==='running','Resume must persist');
check($resume['run_started_at']===$first['run_started_at'],'Resume must not reset previous progress');
adm_prospector_mail_intel_settings_save(false,25);
check(adm_prospector_mail_intel_run_state()==='paused','Disabling must pause a running job');
adm_prospector_mail_intel_settings_save(true,60);
check(adm_prospector_mail_intel_run_state()==='paused','Re-enabling must not auto-resume without one click');
adm_prospector_mail_intel_control('resume');
$failed=adm_prospector_mail_intel_worker_cycle();
check($failed['reason']==='migration_pending','Missing database must fail closed');
check(adm_prospector_mail_intel_run_state()==='error','Unavailable migration must not mark completed');
check(count($GLOBALS['audits'])>=4,'Start and pause must be audited');

$GLOBALS['role']='viewer';
$denied=false;
try{adm_prospector_mail_intel_control('start');}catch(RuntimeException){$denied=true;}
check($denied,'Nonadministrator must be rejected');
$GLOBALS['role']='admin';

$root=dirname(__DIR__);
$php=(string)file_get_contents($root.'/admin/app/prospector_mail_intelligence.php');
$js=(string)file_get_contents($root.'/admin/assets/prospector-mail-accounts.js');
$markup=(string)file_get_contents($root.'/admin/app/prospector_modules.php');
$api=(string)file_get_contents($root.'/admin/api/prospector-mail-accounts.php');
$worker=(string)file_get_contents($root.'/cron/worker.php');
$orchestrator=(string)file_get_contents($root.'/admin/app/prospector_agents/orchestrator.php');
check(str_contains($worker,'adm_prospector_mail_intel_worker_cycle()'),
 'Central cron must run local screening independently from outbound Autopilot');
check(str_contains($worker,'adm_operation_wake_worker_lane'),
 'Central Worker must chain the next bounded batch');
check(str_contains($worker,'$workerLane===\'central\''),
 'Fast and full central lanes must be eligible');
check(str_contains($orchestrator,'handled_by_worker_central'),
 'Autopilot must no longer duplicate the screening batch');
check(str_contains($php,'GET_LOCK(') && str_contains($php,'RELEASE_LOCK('),
 'Concurrent cron and browser chunks require one named lock');
check(str_contains($php,'COUNT(DISTINCT CASE WHEN mi.model_version'),
 'Progress must count unique queued addresses in current version');
check(str_contains($markup,'data-mail-intel-command="start"'), 'Start button missing');
check(str_contains($markup,'data-mail-intel-command="pause"'), 'Pause button missing');
check(str_contains($markup,'data-mail-intel-command="resume"'), 'Resume button missing');
check(str_contains($markup,'data-mail-intel-progress'), 'Progress bar missing');
check(str_contains($js,"'mail_intel_' + command"),'One-click AJAX command missing');
check(str_contains($js,'15000'),'Status should poll when page is visible');
check(str_contains($js,"'mail_intel_tick'"), 'Visible page must recover when background worker fails');
check(str_contains($js,'run_stalled'),'Stalled run must be explained in UI');
check(str_contains($api,"'mail_intel_tick'"),'Fallback tick API missing');
check(str_contains($api,'adm_operation_wake_worker_lane'),'Start must wake central fast Worker');
check(str_contains($php,'recipient_hash_mismatch'),
 'Inconsistent legacy address hashes must be held, not starve the queue');
check(str_contains($php,'run_last_batch_at') && str_contains($php,'worker_last_status'),
 'Diagnostic must report progress heartbeat and Worker state');
check(str_contains($api,"'mail_intel_start'"),'Authorized API mode missing');
check(str_contains($api,'hash_equals'),'CSRF must be retained');
check(!str_contains($php,"adm_set_setting('prospector_email_safety_paused'"),
 'Full-run must never release Guardian pause');
check(!str_contains($php,'finance_mailer_smtp_send('),
 'Full-run must never send SMTP');
check(!str_contains($php,"adm_prospector_email_store(\$email,'confirmed'"),
 'Local screening must never confirm mailbox existence');
echo "PROSPECTOR_MAIL_INTEL_ONE_CLICK_OK\n";
