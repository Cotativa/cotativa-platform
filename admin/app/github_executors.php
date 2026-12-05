<?php

declare(strict_types=1);

/**
 * GitHub workflow executors, isolated from Cotativa's distribution repository.
 * Tokens are stored encrypted in their OWN integrations; a Deploy Center token
 * is never read, reused, forwarded or migrated implicitly.
 */
function adm_github_executor_catalog(): array
{
    return [
        'site_intelligence'=>[
            'slug'=>'github_executor_site_intelligence',
            'name'=>'Executor GitHub · Site Intelligence',
            'workflow'=>'site-intelligence.yml',
            'default_repo'=>'Cotativa/cotativa-admin',
        ],
        'radar_video'=>[
            'slug'=>'github_executor_radar_video',
            'name'=>'Executor GitHub · Radar Video Factory',
            'workflow'=>'radar-video-factory.yml',
            'default_repo'=>'Cotativa/cotativa-admin',
        ],
    ];
}

function adm_github_executor_definition(string $kind): array
{
    $entry=adm_github_executor_catalog()[$kind]??null;
    if(!is_array($entry))throw new InvalidArgumentException('Executor externo desconhecido.');
    return $entry;
}

function adm_github_executor_config(string $kind): array
{
    $definition=adm_github_executor_definition($kind);
    // Synthetic diagnostics may load the engine without the Admin DB helpers.
    // No credentials are ever inferred from the Deploy Center in that case.
    $integration=function_exists('adm_integration')
        ?adm_integration($definition['slug'])
        :['enabled'=>false,'secret'=>'','config'=>[]];
    $config=is_array($integration['config']??null)?$integration['config']:[];
    $repo=trim((string)($config['repo']??$definition['default_repo']));
    $branch=trim((string)($config['branch']??'main'));
    $workflow=(string)$definition['workflow'];
    $token=(string)($integration['secret']??'');
    $enabled=!empty($integration['enabled']);
    // Execution workflows have not been published in the distribution repo.
    $isolated=strcasecmp($repo,'Cotativa/cotativa-platform')!==0;
    return [
        'enabled'=>$enabled&&$isolated,
        'configured'=>$enabled,
        'ready'=>$enabled&&$isolated&&$token!=='',
        'repo'=>$repo,
        'branch'=>$branch,
        'workflow'=>$workflow,
        'token'=>$token,
        'token_configured'=>$token!=='',
        'isolation_ok'=>$isolated,
    ];
}

function adm_github_executor_require_admin(): void
{
    $role=strtolower((string)(adm_user()['role']??''));
    if(!in_array($role,['administrator','admin','superadmin','owner'],true)){
        throw new RuntimeException('Somente o administrador pode configurar executores externos.');
    }
}

function adm_github_executor_save(string $kind,array $input): void
{
    adm_github_executor_require_admin();
    $definition=adm_github_executor_definition($kind);
    $repo=trim((string)($input['repo']??''));
    $branch=trim((string)($input['branch']??'main'));
    $newToken=trim((string)($input['token']??''));
    $enabled=!empty($input['enabled']);
    if(!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D',$repo)){
        throw new InvalidArgumentException('Informe owner/repositório válido para o executor.');
    }
    if(strcasecmp($repo,'Cotativa/cotativa-platform')===0){
        throw new InvalidArgumentException('O repositório de deploy não é um executor GitHub. Use um repositório de processamento separado.');
    }
    if(!preg_match('/^[A-Za-z0-9_.\/-]{1,160}$/D',$branch)
        ||str_contains($branch,'..')||str_starts_with($branch,'/')||str_ends_with($branch,'/')){
        throw new InvalidArgumentException('Branch do executor inválida.');
    }
    $existing=adm_github_executor_config($kind);
    if($enabled&&$newToken===''&&!$existing['token_configured']){
        throw new RuntimeException('Cadastre um token exclusivo com acesso ao workflow antes de ativar o executor.');
    }
    adm_save_integration($definition['slug'],$definition['name'],$enabled,
        ['repo'=>$repo,'branch'=>$branch,'workflow'=>$definition['workflow']],
        $newToken!==''?$newToken:null);
    adm_audit('github_executor_config_saved','integration',$definition['slug'],[
        'executor'=>$kind,'repo'=>$repo,'branch'=>$branch,
        'enabled'=>$enabled,'token_updated'=>$newToken!=='',
    ]);
}

/** Read-only check. Never sends a workflow_dispatch or consumes runner quota. */
function adm_github_executor_check(string $kind): array
{
    adm_github_executor_require_admin();
    $cfg=adm_github_executor_config($kind);
    if(!$cfg['ready'])throw new RuntimeException('Configure e ative a conexão do executor primeiro.');
    if(!function_exists('adm_deploy_http_api'))throw new RuntimeException('Cliente GitHub indisponível.');
    $url='https://api.github.com/repos/'.$cfg['repo'].'/actions/workflows/'.rawurlencode($cfg['workflow']);
    $response=adm_deploy_http_api('GET',$url,$cfg['token']);
    $workflow=(array)($response['json']??[]);
    if((string)($workflow['path']??'')==='' || (string)($workflow['state']??'')!=='active'){
        throw new RuntimeException('Workflow não encontrado ou inativo no repositório de execução.');
    }
    adm_audit('github_executor_readonly_check','integration',$kind,[
        'repo'=>$cfg['repo'],'workflow'=>$cfg['workflow'],'workflow_active'=>true,
    ]);
    return ['ok'=>true,'repo'=>$cfg['repo'],'workflow'=>$cfg['workflow'],'active'=>true];
}

/**
 * Two independent forms (save and test) with no token ever reflected in HTML.
 * Use ONLY from authenticated admin pages.
 */
function adm_github_executor_render_panel(string $kind): void
{
    $cfg=adm_github_executor_config($kind);
    $slug=$kind==='site_intelligence'?'site_intelligence_executor':'radar_video_executor';
    $label=$kind==='site_intelligence'?'SiteOne remoto':'Video Factory GitHub';
    ?>
    <section class="panel" style="margin-top:16px">
      <div class="panel-head">
        <div><span class="eyebrow">EXECUÇÃO INDEPENDENTE DO DEPLOY</span><h3><?=adm_e($label)?></h3></div>
        <span class="pill <?=!empty($cfg['ready'])?'on':''?>"><?=!empty($cfg['ready'])?'CONFIGURADO':'SEM TOKEN'?></span>
      </div>
      <p class="muted">O repositório e o token abaixo não alteram o Deploy Center. Por segurança, o processamento remoto só funciona com esta conexão ativa. O processamento local continua independente.</p>
      <form method="post" class="si-form" style="display:grid;gap:12px;max-width:780px">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="<?=adm_e($slug.'_save')?>">
        <label><span>Repositório do executor</span><input name="repo" required autocomplete="off" value="<?=adm_e($cfg['repo'])?>" placeholder="Cotativa/repo-worker"></label>
        <label><span>Branch</span><input name="branch" required autocomplete="off" value="<?=adm_e($cfg['branch'])?>"></label>
        <label><span>Token exclusivo do executor (em branco mantém o atual)</span><input name="token" type="password" autocomplete="new-password" placeholder="<?=$cfg['token_configured']?'Token configurado':'Adicionar token dedicado'?>"></label>
        <label><input type="checkbox" name="enabled" value="1" <?=$cfg['configured']?'checked':''?>> Habilitar executor remoto (sem iniciar jobs agora)</label>
        <div class="form-actions"><button type="submit" class="btn ghost">Salvar executor</button></div>
      </form>
      <?php if($cfg['ready']):?>
      <form method="post" style="margin-top:10px">
        <input type="hidden" name="csrf" value="<?=adm_e(adm_csrf())?>">
        <input type="hidden" name="action" value="<?=adm_e($slug.'_check')?>">
        <button type="submit" class="btn ghost">Verificar workflow (somente leitura)</button>
      </form>
      <?php endif;?>
      <small>Workflow esperado: <?=adm_e($cfg['workflow'])?>. Nenhum disparo é executado ao salvar ou verificar.</small>
    </section>
    <?php
}
