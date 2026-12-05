<?php

declare(strict_types=1);

/** Offline zero-SMTP checks for the operator's two exact commercial domains. */
$root=dirname(__DIR__);
require_once $root.'/admin/app/prospector_recipient_policy.php';

function recipient_policy_check(bool $ok,string $label): void
{
    if(!$ok)throw new RuntimeException('PROSPECTOR_RECIPIENT_POLICY: '.$label);
}

foreach([
    'vendas@bol.com.br','CONTATO@HOTMAIL.COM','  Cliente@BOL.COM.BR  ',
    'user+opportunity@hotmail.com',
] as $email){
    recipient_policy_check(adm_prospector_recipient_domain_excluded($email),
        'blocked exact domain: '.$email);
    try{
        adm_prospector_recipient_domain_assert_allowed($email);
        throw new RuntimeException('Excluded recipient was allowed');
    }catch(RuntimeException $e){
        recipient_policy_check(str_contains($e->getMessage(),'regra comercial'),
            'explicit denial must stop delivery');
    }
}
foreach([
    'vendas@empresa.com.br','contato@outlook.com','compras@gmail.com',
    'user@hotmail.com.br','user@sub.hotmail.com','x@bol.com.br.evil.example',
    'user@empresa-bol.com.br','malformed-at-hotmail.com',
] as $email){
    recipient_policy_check(!adm_prospector_recipient_domain_excluded($email),
        'must not block a different domain: '.$email);
    adm_prospector_recipient_domain_assert_allowed($email);
}
recipient_policy_check(str_contains(adm_prospector_recipient_domain_allowed_sql('q'),
    "NOT IN ('bol.com.br','hotmail.com')"), 'exact domain SQL denylist');
foreach(['q;DROP TABLE leads','x.test','q a',''] as $alias){
    try{
        adm_prospector_recipient_domain_allowed_sql($alias);
        throw new RuntimeException('SQL identifier accepted unsafe alias: '.$alias);
    }catch(InvalidArgumentException){}
}

class RecipientPolicyStatement
{
    public array $parameters=[];
    public function execute(array $params=[]): bool {$this->parameters=$params;return true;}
    public function rowCount(): int {return 2;}
    public function fetch(): bool {return false;}
}
class RecipientPolicyDatabase
{
    public array $statements=[];
    public function prepare(string $sql): RecipientPolicyStatement
    {
        $this->statements[]=$sql;
        return new RecipientPolicyStatement();
    }
}
function adm_table_exists(string $name): bool {return true;}
function adm_db(): RecipientPolicyDatabase
{
    static $db=null;
    if(!$db)$db=new RecipientPolicyDatabase();
    return $db;
}
function adm_setting(string $key,mixed $default=null): mixed {return false;}
$GLOBALS['recipient_policy_logs']=[];
function adm_log(string $event,array $context=[]): void
{
    $GLOBALS['recipient_policy_logs'][]=[$event,$context];
}

require_once $root.'/admin/app/prospector_email_verification.php';
$mxInvoked=false;
$blocked=adm_prospector_email_review('VENDAS@HOTMAIL.COM',
    static function(string $domain) use (&$mxInvoked): array {
        $mxInvoked=true;
        return [];
    });
recipient_policy_check(($blocked['status']??'')==='blocked'
    && ($blocked['reason']??'')==='recipient_domain_excluded'
    && $mxInvoked===false,'policy blocks before DNS and verification API');

$stored=adm_prospector_email_store('cliente@bol.com.br','confirmed','provider_ok','verifalia',5,'valid');
recipient_policy_check(($stored['status']??'')==='blocked'
    && ($stored['reason']??'')==='recipient_domain_excluded',
    'external mailbox confirmation must never unblock a banned recipient');

$denied=false;
try{adm_prospector_email_assert_sendable('contato@hotmail.com');}
catch(RuntimeException $e){$denied=str_contains($e->getMessage(),'regra comercial');}
recipient_policy_check($denied,'manual SMTP preflight must reject banned domains');

$cancelled=adm_prospector_recipient_domain_cancel_pending();
recipient_policy_check($cancelled===2,'pending queue rows are cancelled without SMTP');
$sql=implode("\n",adm_db()->statements);
recipient_policy_check(str_contains($sql,"q.status='pending'")
    && str_contains($sql,"q.channel='email'")
    && str_contains($sql,"q.status='cancelled'")
    && str_contains($sql,"NOT IN ('bol.com.br','hotmail.com')"),
    'only pending commercial email rows may be cancelled, history preserved');
recipient_policy_check(($GLOBALS['recipient_policy_logs'][0][1]['email_sent']??null)===false,
    'policy cancellation cannot call SMTP');

$checks=[
    'admin/app/prospector_agents/email.php'=>[
        'adm_prospector_recipient_domain_cancel_pending()',
        'adm_prospector_recipient_domain_excluded($email)',
        'adm_prospector_recipient_domain_assert_allowed($to)',
        'adm_prospector_recipient_domain_allowed_sql(',
    ],
    'admin/app/prospector_agents/followup.php'=>[
        'adm_prospector_recipient_domain_excluded($email)',
    ],
    'admin/app/prospector_agents/approved_outreach.php'=>[
        "recipient_domain_excluded",
    ],
    'admin/app/prospector_mail_intelligence.php'=>[
        'adm_prospector_recipient_domain_excluded($email)',
        "'reason'=>'recipient_domain_excluded'",
    ],
    'admin/app/prospector_delivery_readiness.php'=>[
        'adm_prospector_recipient_domain_allowed_sql(',
    ],
    'admin/app/prospector_agents/orchestrator.php'=>[
        "adm_prospector_recipient_domain_allowed_sql('q')",
        'AND ".$allowedRecipients."',
    ],
];
foreach($checks as $file=>$terms){
    $source=file_get_contents($root.'/'.$file);
    recipient_policy_check(is_string($source),'required source exists: '.$file);
    foreach($terms as $term){
        recipient_policy_check(str_contains($source,$term),
            'enforcement missing: '.$file.' / '.$term);
    }
}
$finance=(string)file_get_contents($root.'/admin/app/finance_mailer.php');
recipient_policy_check(!str_contains($finance,'adm_prospector_recipient_domain_'),
    'Finance Lab must remain independent of commercial recipient policy');

echo "PROSPECTOR_RECIPIENT_POLICY_SMOKE_OK excluded=2 manual=blocked queue=cancelled finance=independent\n";
