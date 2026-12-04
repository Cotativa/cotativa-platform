<?php

declare(strict_types=1);

/**
 * Import bounce evidence from Titan / HostGator. Uploaded files and contact
 * details remain on the server; never commit recipient lists to GitHub.
 *
 * No email sending, external validation or provider unpause occurs here.
 */
function adm_prospector_titan_bounce_class(string $info): ?array
{
    if(preg_match('/\b550[\s-]+5\.1\.1\b/i',$info)){
        return ['kind'=>'nonexistent','reason'=>'bounce_hard','verification'=>'invalid'];
    }
    if(preg_match('/\b550[\s-]+5\.2\.1\b/i',$info)){
        return ['kind'=>'inactive','reason'=>'titan_inactive','verification'=>'review'];
    }
    if(preg_match('/\b552[\s-]+5\.2\.2\b/i',$info)){
        return ['kind'=>'full_inactive','reason'=>'titan_quarantine','verification'=>'review'];
    }
    return null;
}

/**
 * Supports the exact CSV from Titan with unquoted commas in the Info field,
 * plus the derived cotativa_destinatarios_rejeitados_revisao.csv export.
 */
function adm_prospector_titan_bounce_parse(string $path): array
{
    if(!is_file($path)||!is_readable($path))throw new RuntimeException('Arquivo CSV não encontrado.');
    $size=filesize($path);
    if($size===false || $size<12 || $size>1048576){
        throw new RuntimeException('O relatório CSV deve ter entre 12 bytes e 1 MB.');
    }
    $stream=fopen($path,'rb');
    if(!$stream)throw new RuntimeException('Não foi possível abrir o CSV.');
    try{
        $header=fgetcsv($stream,8192);
        if(!is_array($header))throw new RuntimeException('CSV sem cabeçalho.');
        $header=array_map(static fn($v)=>mb_strtolower(trim((string)$v)),$header);
        $header[0]=preg_replace('/^\xEF\xBB\xBF/','',$header[0]??'');
        $original=($header[0]??'')==='date'
            &&in_array('recipient',$header,true)&&in_array('sender',$header,true)
            &&in_array('info',$header,true);
        $derived=($header[0]??'')==='destinatario'
            &&in_array('codigo_smtp',$header,true);
        if(!$original&&!$derived){
            throw new RuntimeException('Formato desconhecido. Envie report.csv da Titan ou o CSV de revisão gerado pela Cotativa.');
        }
        $fields=array_flip($header);
        $items=[];$seen=0;$ignored=0;$senders=[];$dates=[];
        while(($row=fgetcsv($stream,8192))!==false){
            if(count($row)===1 && trim((string)$row[0])==='')continue;
            if(++$seen>2000)throw new RuntimeException('Limite de 2.000 linhas por relatório.');
            $get=static fn(string $key): string=>trim((string)($row[$fields[$key]??-1]??''));
            $email=strtolower($original?$get('recipient'):$get('destinatario'));
            $sender=strtolower($original?$get('sender'):$get('remetente'));
            $date=$original?$get('date'):$get('data_utc');
            $info=$original
                ?implode(',',array_slice($row,(int)$fields['info']))
                :$get('codigo_smtp');
            if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>190
                ||!filter_var($sender,FILTER_VALIDATE_EMAIL)
                ||!str_ends_with($sender,'@cotativa.com')
                ||($original && strtolower($get('status'))!=='bounced')){
                $ignored++;continue;
            }
            $class=adm_prospector_titan_bounce_class($info);
            if($class===null){$ignored++;continue;}
            $new=['email'=>$email,'sender'=>$sender,'date'=>mb_substr($date,0,40)]
                +$class;
            if(isset($items[$email])){
                // Strongest explicit failure determines the disposition.
                $rank=['nonexistent'=>3,'inactive'=>2,'full_inactive'=>1];
                if(($rank[$new['kind']]??0)>($rank[$items[$email]['kind']]??0))$items[$email]=$new;
            }else{
                $items[$email]=$new;
            }
            $senders[$sender]=true;
            if($date!=='')$dates[]=$date;
        }
        if(!$items)throw new RuntimeException('Nenhuma rejeição reconhecida. Confira o CSV e os códigos SMTP.');
        $counts=['nonexistent'=>0,'inactive'=>0,'full_inactive'=>0];
        foreach($items as $item)$counts[$item['kind']]++;
        sort($dates);
        return [
            'items'=>array_values($items),
            'summary'=>[
                'unique'=>count($items),'rows'=>$seen,'ignored'=>$ignored,'counts'=>$counts,
                'sender_count'=>count($senders),'first_date'=>$dates[0]??'',
                'last_date'=>$dates[count($dates)-1]??'',
                'file_sha256'=>hash_file('sha256',$path),
                'source'=>$original?'titan_original_csv':'cotativa_review_csv'
            ]
        ];
    }finally{
        fclose($stream);
    }
}

/**
 * Restrict a bulk action to the exact recipient hashes in the Titan file
 * previewed in this authenticated session. Never trust addresses, status,
 * reasons or the alleged number of recipients sent by the browser.
 *
 * The original Titan report SHA-256 is retained as the evidence source.
 */
function adm_prospector_titan_bounce_select(array $parsed,array $selectedKeys): array
{
    if(count($selectedKeys)<1 || count($selectedKeys)>2000){
        throw new InvalidArgumentException('Selecione ao menos um destinatário do relatório Titan.');
    }
    $requested=[];
    foreach($selectedKeys as $hash){
        if(!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)){
            throw new InvalidArgumentException('Seleção de destinatários inválida.');
        }
        if(isset($requested[$hash])){
            throw new InvalidArgumentException('Seleção repetida de destinatário.');
        }
        $requested[$hash]=true;
    }
    $chosen=[];
    foreach((array)($parsed['items']??[]) as $row){
        $email=(string)($row['email']??'');
        $key=hash('sha256',$email);
        if(isset($requested[$key]))$chosen[$key]=$row;
    }
    if(count($chosen)!==count($requested)){
        throw new InvalidArgumentException('A seleção não corresponde à prévia da Titan. Confira o CSV novamente.');
    }
    $summary=(array)($parsed['summary']??[]);
    $summary['source_total']=(int)($summary['unique']??count($parsed['items']??[]));
    $summary['unique']=count($chosen);
    $summary['selected_count']=count($chosen);
    $summary['counts']=['nonexistent'=>0,'inactive'=>0,'full_inactive'=>0];
    foreach($chosen as $row){
        $kind=(string)($row['kind']??'');
        if(!array_key_exists($kind,$summary['counts'])){
            throw new InvalidArgumentException('Classe de rejeição não reconhecida na seleção.');
        }
        $summary['counts'][$kind]++;
    }
    return ['items'=>array_values($chosen),'summary'=>$summary];
}

/** Only addresses in the server-parsed report are exposed to the authorized UI. */
function adm_prospector_titan_bounce_selection_rows(array $parsed): array
{
    $rows=[];
    foreach((array)($parsed['items']??[]) as $row){
        $email=(string)($row['email']??'');
        $rows[]=[
            'email'=>$email,
            'email_key'=>hash('sha256',$email),
            'kind'=>(string)($row['kind']??'')
        ];
    }
    return $rows;
}

function adm_prospector_titan_bounce_preview(array $parsed): array
{
    $summary=$parsed['summary'];
    $summary['already_suppressed']=0;
    $summary['in_queue']=0;
    if(!adm_table_exists('prospector_suppressions')
        ||!adm_table_exists('prospector_outreach_queue'))return $summary;
    $keys=array_map(static fn($r)=>hash('sha256',$r['email']),$parsed['items']);
    $db=adm_db();
    foreach(array_chunk($keys,200) as $batch){
        $params=implode(',',array_fill(0,count($batch),'?'));
        $st=$db->prepare("SELECT COUNT(*) FROM prospector_suppressions
            WHERE email_key IN ($params) AND active=1");
        $st->execute($batch);
        $summary['already_suppressed']+=(int)$st->fetchColumn();
        $st=$db->prepare("SELECT COUNT(DISTINCT recipient_key) FROM prospector_outreach_queue
            WHERE recipient_key IN ($params) AND channel='email' AND status='pending'");
        $st->execute($batch);
        $summary['in_queue']+=(int)$st->fetchColumn();
    }
    return $summary;
}

/**
 * Apply explicitly confirmed evidence, preserving existing suppression reasons
 * (especially opt-out). Atomic on the same PDO connection.
 */
function adm_prospector_titan_bounce_apply(array $parsed): array
{
    if(!adm_table_exists('prospector_suppressions')
        ||!adm_table_exists('prospector_email_verifications')
        ||!adm_table_exists('cotativa_titan_bounce_blocks')){
        throw new RuntimeException('Guardião não está pronto. Atualize as migrações antes de importar.');
    }
    if(empty($parsed['items'])||empty($parsed['summary']['file_sha256'])){
        throw new RuntimeException('Nenhum registro validado para aplicar.');
    }
    $db=adm_db();
    $blocked=0;$already=0;$invalid=0;$quarantine=0;
    $db->beginTransaction();
    try{
        $existing=$db->prepare('SELECT reason FROM prospector_suppressions WHERE email_key=? AND active=1 LIMIT 1');
        $globalBlock=$db->prepare("INSERT INTO cotativa_titan_bounce_blocks
            (email_key,kind,report_sha256,active,created_at,updated_at)
            VALUES(?,?,?,1,NOW(),NOW())
            ON DUPLICATE KEY UPDATE kind=VALUES(kind),report_sha256=VALUES(report_sha256),
                active=1,updated_at=NOW()");
        foreach($parsed['items'] as $item){
            $email=(string)$item['email'];
            $key=hash('sha256',$email);
            // Shared SMTP gateway checks this hash before opening an SMTP
            // connection. All 115 reported recipients are protected even if
            // an existing opt-out reason remains unchanged in Prospector.
            $globalBlock->execute([$key,(string)$item['kind'],
                (string)$parsed['summary']['file_sha256']]);
            $existing->execute([$key]);
            $prior=$existing->fetchColumn();
            $old=adm_prospector_email_verification_row($email);
            $status=(string)$item['verification'];
            if($status==='review' && in_array((string)($old['status']??''),['invalid','blocked'],true)){
                $status=(string)$old['status'];
            }
            $evidence='Titan/HostGator '.(string)$item['kind'].' / '.(string)$item['date'];
            adm_prospector_email_store(
                $email,$status,(string)$item['reason'],'titan_bounce_import',
                (int)($old['lead_id']??0),$evidence
            );
            if($prior!==false){
                // Suppression already active: do not replace an unsubscribe or
                // stronger existing reason. Re-cancel any stale queued rows.
                $db->prepare("UPDATE prospector_outreach_queue
                    SET status='cancelled',last_error='Destinatário já suprimido pelo Guardião.',updated_at=NOW()
                    WHERE recipient_key=? AND status='pending' AND channel='email'")->execute([$key]);
                $already++;continue;
            }
            $meta=[
                'provider'=>'Titan','via'=>'HostGator','report_sha256'=>$parsed['summary']['file_sha256'],
                'reported_date'=>$item['date'],'sender'=>$item['sender'],
                'kind'=>$item['kind'],'review_required'=>$item['kind']!=='nonexistent'
            ];
            if(!adm_prospector_suppress_email(
                $email,(string)$item['reason'],'titan_bounce_import',
                (int)($old['lead_id']??0),$meta
            )){
                throw new RuntimeException('Falha ao registrar supressão. Nenhuma alteração parcial foi concluída.');
            }
            $blocked++;
            if($item['kind']==='nonexistent')$invalid++;
            else $quarantine++;
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    $summary=$parsed['summary']+[
        'new_suppressions'=>$blocked,'already_suppressed'=>$already,
        'new_invalid'=>$invalid,'new_quarantine'=>$quarantine,
        'applied_at'=>adm_now()
    ];
    // Audit only summary and content fingerprint, not the addresses themselves.
    adm_audit('prospector_titan_bounce_report_applied','integration','titan_hostgator',[
        'unique'=>$summary['unique'],'new_suppressions'=>$blocked,
        'already_suppressed'=>$already,'report_sha256'=>$summary['file_sha256'],
        'automatic_mail_sent'=>false,'provider_pause_preserved'=>true
    ]);
    adm_set_setting('prospector_titan_last_bounce_import',$summary,'json');
    return $summary;
}
