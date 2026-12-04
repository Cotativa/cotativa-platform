<?php

declare(strict_types=1);

// Smoke isolado: valida a configuração sem conectar ao MySQL nem enviar e-mails.
$GLOBALS['prospector_test_settings']=[];

function adm_setting(string $key, mixed $default=null): mixed
{
    return $GLOBALS['prospector_test_settings'][$key]??$default;
}
function adm_table_exists(string $table): bool { return false; }

require __DIR__.'/../admin/app/prospector_agents/email.php';

function test_check(bool $result,string $message): void
{
    if(!$result) throw new RuntimeException($message);
}

test_check(adm_prospector_email_daily_limit()===80,'O padrão individual deve ser 80.');
test_check(adm_prospector_email_global_daily_limit()===80,'O padrão global conservador deve ser 80.');
test_check(adm_prospector_email_global_window()['remaining']===0,'Sem rastreamento de consumo, o limite global deve falhar fechado.');
$GLOBALS['prospector_test_settings']['prospector_autopilot_global_daily_email_limit']=150;
test_check(adm_prospector_email_global_daily_limit()===100,'A cota global nunca deve superar 100.');
$GLOBALS['prospector_test_settings']['prospector_autopilot_daily_email_limit']=35;
test_check(adm_prospector_email_daily_limit()===35,'A preferência do painel deve ser utilizada.');

$window=adm_prospector_email_sender_window([
    'email'=>'','daily_limit'=>35,'registered_at'=>date('Y-m-d H:i:s',time()-120),
]);
test_check($window['limit']===35 && $window['sent']===0 && $window['remaining']===35,'A janela deve respeitar o novo limite sem zerar o histórico.');

$GLOBALS['prospector_test_settings']['prospector_autopilot_daily_email_limit']=999;
test_check(adm_prospector_email_daily_limit()===100,'O teto defensivo por caixa é 100.');
$GLOBALS['prospector_test_settings']['prospector_autopilot_daily_email_limit']=0;
test_check(adm_prospector_email_daily_limit()===1,'O piso defensivo é 1.');

foreach([0,101,501] as $invalid){
    try{
        adm_prospector_email_sender_set_daily_limit($invalid);
        throw new RuntimeException('Valor inválido foi aceito: '.$invalid);
    }catch(InvalidArgumentException){}
}
try{
    adm_prospector_email_sender_set_daily_limit(40);
    throw new RuntimeException('Sem tabela de remetentes deveria impedir o salvamento.');
}catch(RuntimeException $e){
    test_check(str_contains($e->getMessage(),'Atualize o sistema'),'A ausência da tabela deve ser informada.');
}

foreach([0,101,501] as $invalid){
    try{
        adm_prospector_email_global_set_daily_limit($invalid);
        throw new RuntimeException('Limite geral acima de 100 ou inválido aceito.');
    }catch(InvalidArgumentException){}
}
$ui=file_get_contents(__DIR__.'/../admin/app/prospector_modules.php');
$router=file_get_contents(__DIR__.'/../admin/index.php');
test_check(str_contains((string)$ui,'prospector_email_limit_save'),'Formulário de limite individual ausente.');
test_check(str_contains((string)$ui,'prospector_email_global_limit_save'),'Formulário de limite geral ausente.');
test_check(str_contains((string)$ui,'max="100"'),'HTML deve impedir teto acima de 100.');
test_check(str_contains((string)$router,"if(\$action==='prospector_email_limit_save')"),'Rota de salvamento individual ausente.');
test_check(str_contains((string)$router,"if(\$action==='prospector_email_global_limit_save')"),'Rota de salvamento geral ausente.');
$sendCode=file_get_contents(__DIR__.'/../admin/app/prospector_intelligence.php');
test_check(substr_count((string)$sendCode,'adm_prospector_email_send_with_quota(')>=2,
    'Envio manual e follow-up não usam a cota conjunta.');
$quotaCode=file_get_contents(__DIR__.'/../admin/app/prospector_agents/email.php');
test_check(str_contains((string)$quotaCode,"SELECT GET_LOCK("),'A cota conjunta deve serializar envios simultâneos.');

echo "Prospector e-mail limit smoke OK\n";
