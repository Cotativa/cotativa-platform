<?php

declare(strict_types=1);

// Test with fakes; never make Meta network requests and never touch production.
$GLOBALS['mock_settings']=[];
$GLOBALS['mock_queries']=[];
function adm_setting(string $key,mixed $default=null): mixed {
    return $GLOBALS['mock_settings'][$key]??$default;
}
function adm_set_setting(string $key,mixed $value,string $type='string'): void {
    $GLOBALS['mock_settings'][$key]=$value;
}
function adm_audit(string $action,string $entity,string $id,array $payload=[]): void {}
function adm_log(string $event,array $payload=[]): void {}
class MetaGuardFakeStatement {
    public function __construct(private string $sql){}
    public function execute(array $values=[]): bool {
        $GLOBALS['mock_queries'][]=[$this->sql,$values];
        return true;
    }
}
class MetaGuardFakeDB {
    public function prepare(string $sql): MetaGuardFakeStatement {return new MetaGuardFakeStatement($sql);}
}
function adm_db(): MetaGuardFakeDB {return new MetaGuardFakeDB();}

require dirname(__DIR__).'/admin/app/social_media.php';

if(!adm_social_meta_instagram_restricted_error('Meta API: Application request limit reached · OAuthException · 2207051')){
    throw new RuntimeException('Meta 2207051 detection failed');
}
if(adm_social_meta_instagram_restricted_error('Meta API: Access token expired · OAuthException · 190')){
    throw new RuntimeException('Expired token wrongly classified as rate limit');
}

$state=adm_social_meta_instagram_open_hold(1,'Meta API: Application request limit reached · OAuthException · 2207051');
if(empty($state['active']) || empty($state['until'])){
    throw new RuntimeException('Instagram hold was not enabled');
}
if(count($GLOBALS['mock_queries'])!==1
    || !str_contains($GLOBALS['mock_queries'][0][0],"type='social_publish'")
    || !str_contains($GLOBALS['mock_queries'][0][0],"='instagram'")){
    throw new RuntimeException('Only Instagram jobs should be rescheduled');
}
$again=adm_social_meta_instagram_open_hold(1,'META_INSTAGRAM_PUBLISH_HOLD');
if($again['until']!==$state['until']||count($GLOBALS['mock_queries'])!==1){
    throw new RuntimeException('Duplicate hold extended the window or repeated the update');
}
try {
    adm_social_publish_instagram(
        ['workspace_id'=>1,'media_type'=>'image'],
        ['access_token'=>'test-token','remote_id'=>'123']
    );
    throw new RuntimeException('Publishing was not blocked during an active hold');
} catch (RuntimeException $e) {
    if(!str_contains($e->getMessage(),'META_INSTAGRAM_PUBLISH_HOLD')){
        throw $e;
    }
}
echo "SOCIAL_META_2207051_GUARD_OK\n";
