<?php

require_once __DIR__ . '/finance_payment_allocation.php';
require_once __DIR__ . '/finance_mercado_pago.php';

function finance_lab_e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function finance_lab_money($value)
{
    return 'R$ ' . number_format((float)$value, 2, ',', '.');
}

function finance_lab_table_exists($table)
{
    return adm_table_exists((string)$table);
}

function finance_lab_query_all($sql, $params)
{
    try {
        $st = adm_db()->prepare($sql);
        $st->execute($params);
        return array('ok'=>true, 'rows'=>$st->fetchAll() ?: array(), 'error'=>'');
    } catch (Throwable $e) {
        return array('ok'=>false, 'rows'=>array(), 'error'=>$e->getMessage());
    }
}

function finance_lab_query_value($sql, $params)
{
    try {
        $st = adm_db()->prepare($sql);
        $st->execute($params);
        return array('ok'=>true, 'value'=>$st->fetchColumn(), 'error'=>'');
    } catch (Throwable $e) {
        return array('ok'=>false, 'value'=>0, 'error'=>$e->getMessage());
    }
}

function finance_lab_save_client($input)
{
    if (!finance_lab_table_exists('billing_clients')) {
        throw new RuntimeException('A tabela billing_clients nao esta disponivel.');
    }

    $name = trim((string)($input['name'] ?? ''));
    $company = trim((string)($input['company_name'] ?? ''));
    $document = trim((string)($input['document'] ?? ''));
    $email = trim((string)($input['email'] ?? ''));
    $whatsapp = trim((string)($input['whatsapp'] ?? ''));
    $phone = trim((string)($input['phone'] ?? ''));
    $notes = trim((string)($input['notes'] ?? ''));

    if ($name === '') {
        throw new RuntimeException('Informe o nome do cliente.');
    }
    if (strlen($name) > 190) {
        throw new RuntimeException('O nome do cliente e muito longo.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Informe um e-mail valido.');
    }

    $st = adm_db()->prepare(
        "INSERT INTO billing_clients
        (name,company_name,document,email,whatsapp,phone,notes,active,created_at,updated_at)
        VALUES (?,?,?,?,?,?,?,1,NOW(),NOW())"
    );
    $st->execute(array($name,$company,$document,$email,$whatsapp,$phone,$notes));

    $id = (int)adm_db()->lastInsertId();
    adm_audit('finance_lab_client_created','billing_client',(string)$id,array(
        'name'=>$name,
        'company_name'=>$company,
        'source'=>'finance_lab_v4.25.2'
    ));
    adm_log('FINANCE_LAB_CLIENT_CREATED',array('client_id'=>$id,'name'=>$name));

    return $id;
}

function finance_lab_update_client($input)
{
    if (!finance_lab_table_exists('billing_clients')) {
        throw new RuntimeException('A tabela billing_clients nao esta disponivel.');
    }

    $clientId=(int)($input['client_id'] ?? 0);
    if($clientId<=0) throw new RuntimeException('Cliente invalido.');

    $name=trim((string)($input['name'] ?? ''));
    $company=trim((string)($input['company_name'] ?? ''));
    $document=trim((string)($input['document'] ?? ''));
    $email=trim((string)($input['email'] ?? ''));
    $whatsapp=trim((string)($input['whatsapp'] ?? ''));
    $phone=trim((string)($input['phone'] ?? ''));
    $notes=trim((string)($input['notes'] ?? ''));
    $active=!empty($input['active'])?1:0;

    if($name==='') throw new RuntimeException('Informe o nome do cliente.');
    if(strlen($name)>190) throw new RuntimeException('O nome do cliente e muito longo.');
    if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)){
        throw new RuntimeException('Informe um e-mail valido.');
    }

    $exists=finance_lab_query_value("SELECT COUNT(*) FROM billing_clients WHERE id=?",array($clientId));
    if(!$exists['ok']||(int)$exists['value']!==1) throw new RuntimeException('Cliente nao encontrado.');

    $st=adm_db()->prepare(
        "UPDATE billing_clients
         SET name=?,company_name=?,document=?,email=?,whatsapp=?,phone=?,notes=?,active=?,updated_at=NOW()
         WHERE id=?"
    );
    $st->execute(array($name,$company,$document,$email,$whatsapp,$phone,$notes,$active,$clientId));

    adm_audit('finance_lab_client_updated','billing_client',(string)$clientId,array(
        'name'=>$name,
        'company_name'=>$company,
        'email_configured'=>$email!=='',
        'whatsapp_configured'=>$whatsapp!=='',
        'active'=>$active,
        'source'=>'finance_lab_v4.26.15'
    ));
    adm_log('FINANCE_LAB_CLIENT_UPDATED',array(
        'client_id'=>$clientId,
        'name'=>$name,
        'email_configured'=>$email!=='',
        'active'=>$active
    ));

    return $clientId;
}


function finance_lab_parse_money($value)
{
    $raw = trim((string)$value);
    if ($raw === '') return 0.0;
    $raw = str_replace(' ', '', $raw);
    if (strpos($raw, ',') !== false) {
        $raw = str_replace('.', '', $raw);
        $raw = str_replace(',', '.', $raw);
    }
    if (!is_numeric($raw)) {
        throw new RuntimeException('Informe um valor mensal valido.');
    }
    return round((float)$raw, 2);
}

function finance_lab_valid_date($value)
{
    $value = trim((string)$value);
    if ($value === '') return true;
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value;
}

function finance_lab_save_contract($input)
{
    if (!finance_lab_table_exists('billing_contracts')) {
        throw new RuntimeException('A tabela billing_contracts nao esta disponivel.');
    }
    if (!finance_lab_table_exists('billing_contract_services')) {
        throw new RuntimeException('A relacao de servicos do contrato ainda nao esta disponivel.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    if ($clientId <= 0) {
        throw new RuntimeException('Cliente invalido.');
    }
    $q = finance_lab_query_value("SELECT COUNT(*) FROM billing_clients WHERE id=?", array($clientId));
    if (!$q['ok'] || (int)$q['value'] !== 1) {
        throw new RuntimeException('Cliente nao encontrado.');
    }

    $allowed = array(
        'Criacao/Manutencao de Sites',
        'Google Ads',
        'Meta Ads',
        'SEO',
        'Google Perfil da Empresa',
        'Gestao de Redes Sociais',
        'Identidade Visual/Logotipo',
        'Presenca Digital',
        'Outro/Personalizado'
    );

    $postedServices = $input['services'] ?? array();
    if (!is_array($postedServices)) {
        $postedServices = array();
    }

    $selected = array();
    foreach ($postedServices as $service) {
        $service = trim((string)$service);
        if (!in_array($service, $allowed, true)) {
            continue;
        }
        if (!in_array($service, $selected, true)) {
            $selected[] = $service;
        }
    }
    if (!$selected) {
        throw new RuntimeException('Selecione pelo menos um servico.');
    }

    $custom = trim((string)($input['custom_service'] ?? ''));
    $services = array();
    foreach ($selected as $service) {
        if ($service === 'Outro/Personalizado') {
            if ($custom === '') {
                throw new RuntimeException('Informe o servico personalizado.');
            }
            if (strlen($custom) > 190) {
                throw new RuntimeException('O nome do servico personalizado e muito longo.');
            }
            $services[] = $custom;
        } else {
            $services[] = $service;
        }
    }
    $services = array_values(array_unique($services));

    $amount = finance_lab_parse_money($input['monthly_amount'] ?? '');
    if ($amount < 0) {
        throw new RuntimeException('O valor mensal nao pode ser negativo.');
    }

    $billingDayRaw = trim((string)($input['billing_day'] ?? ''));
    $billingDay = null;
    if ($billingDayRaw !== '') {
        $billingDay = (int)$billingDayRaw;
        if ($billingDay < 1 || $billingDay > 31) {
            throw new RuntimeException('O dia de cobranca deve estar entre 1 e 31.');
        }
    }

    $startsOn = trim((string)($input['starts_on'] ?? ''));
    if (!finance_lab_valid_date($startsOn)) {
        throw new RuntimeException('Informe uma data de inicio valida.');
    }
    $description = trim((string)($input['description'] ?? ''));

    if (count($services) === 1) {
        $title = $services[0];
    } else {
        $joined = implode(' + ', $services);
        $title = strlen($joined) <= 190 ? $joined : 'Pacote de ' . count($services) . ' servicos';
    }

    $db = adm_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare(
            "INSERT INTO billing_contracts
            (client_id,title,description,monthly_amount,billing_day,starts_on,ends_on,status,created_at,updated_at)
            VALUES (?,?,?,?,?,?,NULL,'active',NOW(),NOW())"
        );
        $st->execute(array(
            $clientId,
            $title,
            $description,
            $amount,
            $billingDay,
            $startsOn !== '' ? $startsOn : null
        ));

        $id = (int)$db->lastInsertId();
        $serviceInsert = $db->prepare(
            "INSERT INTO billing_contract_services
            (contract_id,service_name,created_at)
            VALUES (?,?,NOW())"
        );
        foreach ($services as $serviceName) {
            $serviceInsert->execute(array($id,$serviceName));
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    adm_audit('finance_lab_contract_created','billing_contract',(string)$id,array(
        'client_id'=>$clientId,
        'title'=>$title,
        'services'=>$services,
        'monthly_amount'=>$amount,
        'source'=>'finance_lab_v4.25.4'
    ));
    adm_log('FINANCE_LAB_CONTRACT_CREATED',array(
        'contract_id'=>$id,
        'client_id'=>$clientId,
        'services'=>$services,
        'monthly_amount'=>$amount
    ));

    return $id;
}

function finance_lab_update_contract($input)
{
    if (!finance_lab_table_exists('billing_contracts') || !finance_lab_table_exists('billing_contract_services')) {
        throw new RuntimeException('Estrutura de contratos indisponivel.');
    }

    $contractId = (int)($input['contract_id'] ?? 0);
    $clientId = (int)($input['client_id'] ?? 0);
    if ($contractId <= 0 || $clientId <= 0) {
        throw new RuntimeException('Contrato invalido.');
    }

    $q = finance_lab_query_all(
        "SELECT * FROM billing_contracts WHERE id=? AND client_id=? LIMIT 1",
        array($contractId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) {
        throw new RuntimeException('Contrato nao encontrado para este cliente.');
    }
    $before = $q['rows'][0];

    $allowed = array(
        'Criacao/Manutencao de Sites',
        'Google Ads',
        'Meta Ads',
        'SEO',
        'Google Perfil da Empresa',
        'Gestao de Redes Sociais',
        'Identidade Visual/Logotipo',
        'Presenca Digital',
        'Outro/Personalizado'
    );

    $postedServices = $input['services'] ?? array();
    if (!is_array($postedServices)) $postedServices = array();

    $selected = array();
    foreach ($postedServices as $service) {
        $service = trim((string)$service);
        if (in_array($service,$allowed,true) && !in_array($service,$selected,true)) {
            $selected[] = $service;
        }
    }
    if (!$selected) throw new RuntimeException('Selecione pelo menos um servico.');

    $custom = trim((string)($input['custom_service'] ?? ''));
    $services = array();
    foreach ($selected as $service) {
        if ($service === 'Outro/Personalizado') {
            if ($custom === '') throw new RuntimeException('Informe o servico personalizado.');
            if (strlen($custom) > 190) throw new RuntimeException('O nome do servico personalizado e muito longo.');
            $services[] = $custom;
        } else {
            $services[] = $service;
        }
    }
    $services = array_values(array_unique($services));

    $amount = finance_lab_parse_money($input['monthly_amount'] ?? '');
    if ($amount < 0) throw new RuntimeException('O valor mensal nao pode ser negativo.');

    $billingDayRaw = trim((string)($input['billing_day'] ?? ''));
    $billingDay = null;
    if ($billingDayRaw !== '') {
        $billingDay = (int)$billingDayRaw;
        if ($billingDay < 1 || $billingDay > 31) throw new RuntimeException('O dia de cobranca deve estar entre 1 e 31.');
    }

    $startsOn = trim((string)($input['starts_on'] ?? ''));
    if (!finance_lab_valid_date($startsOn)) throw new RuntimeException('Informe uma data de inicio valida.');

    $status = (string)($input['status'] ?? 'active');
    if (!in_array($status,array('active','inactive'),true)) $status = 'active';

    $description = trim((string)($input['description'] ?? ''));

    if (count($services) === 1) {
        $title = $services[0];
    } else {
        $joined = implode(' + ', $services);
        $title = strlen($joined) <= 190 ? $joined : 'Pacote de ' . count($services) . ' servicos';
    }

    $db = adm_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare(
            "UPDATE billing_contracts
             SET title=?,description=?,monthly_amount=?,billing_day=?,starts_on=?,status=?,updated_at=NOW()
             WHERE id=? AND client_id=?"
        );
        $st->execute(array(
            $title,
            $description,
            $amount,
            $billingDay,
            $startsOn !== '' ? $startsOn : null,
            $status,
            $contractId,
            $clientId
        ));

        $db->prepare("DELETE FROM billing_contract_services WHERE contract_id=?")->execute(array($contractId));
        $serviceInsert = $db->prepare(
            "INSERT INTO billing_contract_services(contract_id,service_name,created_at) VALUES (?,?,NOW())"
        );
        foreach ($services as $serviceName) {
            $serviceInsert->execute(array($contractId,$serviceName));
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_contract_updated','billing_contract',(string)$contractId,array(
        'client_id'=>$clientId,
        'before'=>array(
            'title'=>$before['title'] ?? '',
            'monthly_amount'=>$before['monthly_amount'] ?? 0,
            'billing_day'=>$before['billing_day'] ?? null,
            'starts_on'=>$before['starts_on'] ?? null,
            'status'=>$before['status'] ?? ''
        ),
        'after'=>array(
            'title'=>$title,
            'services'=>$services,
            'monthly_amount'=>$amount,
            'billing_day'=>$billingDay,
            'starts_on'=>$startsOn,
            'status'=>$status
        ),
        'source'=>'finance_lab_v4.25.5'
    ));
    adm_log('FINANCE_LAB_CONTRACT_UPDATED',array(
        'contract_id'=>$contractId,
        'client_id'=>$clientId,
        'services'=>$services,
        'monthly_amount'=>$amount,
        'status'=>$status
    ));

    return $contractId;
}

function finance_lab_ai_service_label($service)
{
    $map = array(
        'Criacao/Manutencao de Sites'=>'Criação/Manutenção de Sites',
        'Google Ads'=>'Google Ads',
        'Meta Ads'=>'Meta Ads',
        'SEO'=>'SEO',
        'Google Perfil da Empresa'=>'Google Perfil da Empresa',
        'Gestao de Redes Sociais'=>'Gestão de Redes Sociais',
        'Identidade Visual/Logotipo'=>'Identidade Visual/Logotipo',
        'Presenca Digital'=>'Presença Digital',
        'Outro/Personalizado'=>'Outro/Personalizado'
    );
    return $map[(string)$service] ?? (string)$service;
}

function finance_lab_description_needs_ptbr_revision($text)
{
    $text = (string)$text;
    if ($text === '') return false;
    return preg_match(
        '/\\b(voce|descricao|prestacao|prestacoes|servico|servicos|criacao|manutencao|gestao|otimizacao|estrategia|estrategias|presenca|conteudo|conteudos|trafego|analise|analises|publicacao|publicacoes|comunicacao|integracao|integracoes|configuracao|configuracoes|operacao|operacoes|solucao|solucoes)\\b/iu',
        $text
    ) === 1;
}

function finance_lab_fix_common_ptbr_accents($text)
{
    $pairs = array(
        'voce'=>'você','descricao'=>'descrição','prestacao'=>'prestação','prestacoes'=>'prestações',
        'servico'=>'serviço','servicos'=>'serviços','criacao'=>'criação','manutencao'=>'manutenção',
        'gestao'=>'gestão','otimizacao'=>'otimização','estrategia'=>'estratégia','estrategias'=>'estratégias',
        'presenca'=>'presença','conteudo'=>'conteúdo','conteudos'=>'conteúdos','trafego'=>'tráfego',
        'analise'=>'análise','analises'=>'análises','publicacao'=>'publicação','publicacoes'=>'publicações',
        'comunicacao'=>'comunicação','integracao'=>'integração','integracoes'=>'integrações',
        'configuracao'=>'configuração','configuracoes'=>'configurações','operacao'=>'operação',
        'operacoes'=>'operações','solucao'=>'solução','solucoes'=>'soluções'
    );

    foreach ($pairs as $plain=>$accented) {
        $text = preg_replace_callback(
            '/\\b'.preg_quote($plain,'/').'\\b/iu',
            static function($m) use ($accented) {
                $original=(string)$m[0];
                if ($original!=='' && function_exists('mb_strtoupper') && mb_strtoupper($original,'UTF-8')===$original) {
                    return mb_strtoupper($accented,'UTF-8');
                }
                if ($original!=='' && function_exists('mb_substr')) {
                    $first=mb_substr($original,0,1,'UTF-8');
                    if (mb_strtoupper($first,'UTF-8')===$first && mb_strtolower($first,'UTF-8')!==$first) {
                        return mb_strtoupper(mb_substr($accented,0,1,'UTF-8'),'UTF-8').mb_substr($accented,1,mb_strlen($accented,'UTF-8'),'UTF-8');
                    }
                }
                return $accented;
            },
            (string)$text
        );
    }
    return (string)$text;
}

function finance_lab_generate_contract_description($input)
{
    if (!function_exists('adm_gemini_request')) {
        throw new RuntimeException('O motor de IA da Cotativa nao esta disponivel.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    if ($clientId <= 0) {
        throw new RuntimeException('Cliente invalido.');
    }

    $q = finance_lab_query_all(
        "SELECT id,name,company_name FROM billing_clients WHERE id=? LIMIT 1",
        array($clientId)
    );
    if (!$q['ok'] || !$q['rows']) {
        throw new RuntimeException('Cliente nao encontrado.');
    }
    $client = $q['rows'][0];

    $allowed = array(
        'Criacao/Manutencao de Sites',
        'Google Ads',
        'Meta Ads',
        'SEO',
        'Google Perfil da Empresa',
        'Gestao de Redes Sociais',
        'Identidade Visual/Logotipo',
        'Presenca Digital',
        'Outro/Personalizado'
    );

    $postedServices = $input['services'] ?? array();
    if (!is_array($postedServices)) $postedServices = array();

    $selected = array();
    foreach ($postedServices as $service) {
        $service = trim((string)$service);
        if (in_array($service,$allowed,true) && !in_array($service,$selected,true)) {
            $selected[] = $service;
        }
    }
    if (!$selected) {
        throw new RuntimeException('Selecione pelo menos um servico antes de gerar a descricao.');
    }

    $custom = trim((string)($input['custom_service'] ?? ''));
    $services = array();
    foreach ($selected as $service) {
        if ($service === 'Outro/Personalizado') {
            if ($custom === '') {
                throw new RuntimeException('Informe o servico personalizado antes de gerar a descricao.');
            }
            $services[] = $custom;
        } else {
            $services[] = $service;
        }
    }
    $services = array_values(array_unique($services));

    $amountText = trim((string)($input['monthly_amount'] ?? ''));
    $amount = $amountText !== '' ? finance_lab_parse_money($amountText) : 0.0;

    $billingDayRaw = trim((string)($input['billing_day'] ?? ''));
    $billingDay = '';
    if ($billingDayRaw !== '') {
        $day = (int)$billingDayRaw;
        if ($day < 1 || $day > 31) {
            throw new RuntimeException('O dia de cobranca deve estar entre 1 e 31.');
        }
        $billingDay = (string)$day;
    }

    $startsOn = trim((string)($input['starts_on'] ?? ''));
    if (!finance_lab_valid_date($startsOn)) {
        throw new RuntimeException('Informe uma data de inicio valida.');
    }

    $company = trim((string)($client['company_name'] ?? ''));
    $clientName = trim((string)($client['name'] ?? 'Cliente'));

    $aiServices = array();
    foreach ($services as $serviceName) {
        $aiServices[] = finance_lab_ai_service_label($serviceName);
    }

    $context = array(
        'cliente'=>$clientName,
        'empresa'=>$company,
        'serviços'=>$aiServices,
        'início'=>$startsOn,
        'valor_mensal_total'=>$amount > 0 ? finance_lab_money($amount) : '',
        'dia_cobrança'=>$billingDay
    );

    $prompt = "Você é o assistente comercial da Cotativa. Gere uma descrição profissional de escopo para um contrato recorrente de marketing digital e tecnologia.\n"
        ."Escreva em português do Brasil, em um único parágrafo objetivo e comercial, entre 80 e 150 palavras.\n"
        ."Use ortografia brasileira correta, com acentuação, cedilha e pontuação. Nunca remova acentos para simplificar o texto.\n"
        ."Use somente os serviços informados. Não invente entregáveis, garantias, resultados, prazos, canais ou responsabilidades que não estejam implícitos nos serviços selecionados.\n"
        ."Se houver data de início, mencione que a prestação é contínua desde essa data, de forma natural.\n"
        ."Não mencione valor, dia de cobrança ou termos financeiros no texto final; esses dados servem apenas como contexto administrativo.\n"
        ."Não use markdown, título, lista, aspas ou saudação. Retorne somente a descrição pronta para colar no campo Escopo.\n"
        ."A saída deve ser texto UTF-8 em português do Brasil, preservando todos os acentos necessários.\n\n"
        ."DADOS DO CONTRATO:\n"
        .json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $result = adm_gemini_request($prompt, null, null, null, 1200, 'finance_contract_description');
    if (empty($result['ok'])) {
        throw new RuntimeException((string)($result['message'] ?? 'Nao foi possivel gerar a descricao com IA.'));
    }

    $description = trim((string)($result['detail'] ?? ''));
    $description = preg_replace('/^\\x60\\x60\\x60(?:text|markdown)?\\s*|\\s*\\x60\\x60\\x60$/iu','',$description);
    $description = trim((string)$description);
    if ($description === '') {
        throw new RuntimeException('A IA respondeu sem uma descrição utilizável.');
    }

    $ptbrRevisionUsed = false;
    $ptbrRevisionModel = '';
    if (finance_lab_description_needs_ptbr_revision($description)) {
        $revisionPrompt = "Revise o texto abaixo somente para corrigir ortografia, acentuação, cedilha e pontuação do português do Brasil.\n"
            ."Preserve exatamente o sentido, os fatos, nomes próprios, datas, serviços e responsabilidades já presentes.\n"
            ."Não acrescente nem remova serviços, promessas, entregáveis ou informações.\n"
            ."Retorne apenas o mesmo parágrafo revisado, em UTF-8, com acentuação correta.\n\n"
            ."TEXTO PARA REVISÃO:\n".$description;

        $revision = adm_gemini_request($revisionPrompt, null, null, null, 1200, 'finance_contract_description_ptbr_revision');
        if (!empty($revision['ok'])) {
            $revised = trim((string)($revision['detail'] ?? ''));
            $revised = preg_replace('/^\\x60\\x60\\x60(?:text|markdown)?\\s*|\\s*\\x60\\x60\\x60$/iu','',$revised);
            $revised = trim((string)$revised);
            if ($revised !== '') {
                $description = $revised;
                $ptbrRevisionUsed = true;
                $ptbrRevisionModel = (string)($revision['model'] ?? '');
            }
        }

        if (finance_lab_description_needs_ptbr_revision($description)) {
            $description = finance_lab_fix_common_ptbr_accents($description);
        }
    }

    adm_log('FINANCE_LAB_AI_DESCRIPTION_GENERATED',array(
        'client_id'=>$clientId,
        'services'=>$services,
        'model'=>(string)($result['model'] ?? ''),
        'fallback_used'=>!empty($result['fallback_used']),
        'ptbr_revision_used'=>$ptbrRevisionUsed,
        'ptbr_revision_model'=>$ptbrRevisionModel,
        'ptbr_quality_guard'=>true
    ));

    return array(
        'description'=>$description,
        'model'=>(string)($result['model'] ?? ''),
        'fallback_used'=>!empty($result['fallback_used']),
        'ptbr_revision_used'=>$ptbrRevisionUsed
    );
}

function finance_lab_parse_installment_amount($value)
{
    $raw = trim((string)$value);
    if ($raw === '') {
        throw new RuntimeException('Informe o valor de todas as parcelas.');
    }
    $raw = str_replace(' ', '', $raw);
    if (strpos($raw, ',') !== false) {
        $raw = str_replace('.', '', $raw);
        $raw = str_replace(',', '.', $raw);
    }
    if (!is_numeric($raw)) {
        throw new RuntimeException('Informe um valor de parcela valido.');
    }
    $amount = round((float)$raw, 2);
    if ($amount <= 0) {
        throw new RuntimeException('Cada parcela precisa ter valor maior que zero.');
    }
    return $amount;
}

function finance_lab_competence_date($value)
{
    $value = trim((string)$value);
    if (!preg_match('/^\d{4}-\d{2}$/', $value)) {
        throw new RuntimeException('Informe uma competencia valida.');
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value . '-01');
    if (!$date || $date->format('Y-m') !== $value) {
        throw new RuntimeException('Informe uma competencia valida.');
    }
    return $date->format('Y-m-d');
}

function finance_lab_recurring_due_date($competenceMonth,$billingDay)
{
    $competenceMonth = trim((string)$competenceMonth);
    if (!preg_match('/^\d{4}-\d{2}$/',$competenceMonth)) {
        throw new RuntimeException('Competência inválida para cobrança recorrente.');
    }
    $date = DateTime::createFromFormat('!Y-m-d',$competenceMonth.'-01');
    if (!$date || $date->format('Y-m') !== $competenceMonth) {
        throw new RuntimeException('Competência inválida para cobrança recorrente.');
    }
    $lastDay = (int)$date->format('t');
    $day = max(1,min($lastDay,(int)$billingDay));
    return $competenceMonth.'-'.str_pad((string)$day,2,'0',STR_PAD_LEFT);
}

function finance_lab_clock()
{
    return new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo'));
}

function finance_lab_repair_recurring_competency_charge($contract,$competenceDate,$source='runtime')
{
    $contractId=(int)($contract['id']??0);
    $clientId=(int)($contract['client_id']??0);
    $billingDay=(int)($contract['billing_day']??0);
    if($contractId<=0||$clientId<=0||$billingDay<1||$billingDay>31){
        return array('repaired'=>false,'reason'=>'invalid_contract');
    }

    $db=adm_db();
    $cpSt=$db->prepare("SELECT id,expected_amount,status FROM billing_competencies WHERE contract_id=? AND competence_date=? LIMIT 1");
    $cpSt->execute(array($contractId,$competenceDate));
    $competency=$cpSt->fetch();
    if(!$competency) return array('repaired'=>false,'reason'=>'competency_missing');

    $competencyId=(int)$competency['id'];
    $countSt=$db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=?");
    $countSt->execute(array($competencyId));
    if((int)$countSt->fetchColumn()>0) return array('repaired'=>false,'reason'=>'charge_exists');

    $db->beginTransaction();
    try{
        $lock=$db->prepare("SELECT id,expected_amount,status FROM billing_competencies WHERE id=? FOR UPDATE");
        $lock->execute(array($competencyId));
        $lockedCompetency=$lock->fetch();
        if(!$lockedCompetency){
            $db->rollBack();
            return array('repaired'=>false,'reason'=>'competency_disappeared');
        }

        $dup=$db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=?");
        $dup->execute(array($competencyId));
        if((int)$dup->fetchColumn()>0){
            $db->rollBack();
            return array('repaired'=>false,'reason'=>'charge_created_by_other_worker');
        }

        $contractLock=$db->prepare("SELECT id,client_id,title,monthly_amount,billing_day,status FROM billing_contracts WHERE id=? FOR UPDATE");
        $contractLock->execute(array($contractId));
        $lockedContract=$contractLock->fetch();
        if(!$lockedContract||(string)$lockedContract['status']!=='active'){
            $db->rollBack();
            return array('repaired'=>false,'reason'=>'contract_inactive');
        }

        $amount=round((float)($lockedCompetency['expected_amount']??0),2);
        if($amount<=0) $amount=round((float)($lockedContract['monthly_amount']??0),2);
        if($amount<=0){
            $db->rollBack();
            return array('repaired'=>false,'reason'=>'invalid_amount');
        }

        $month=substr($competenceDate,0,7);
        $dueDate=finance_lab_recurring_due_date($month,(int)$lockedContract['billing_day']);
        $description='Mensalidade '.(string)($lockedContract['title']??'Contrato')
            .' · '.date('m/Y',strtotime($competenceDate)).' · Parcela 1/1';
        if(function_exists('mb_substr')) $description=mb_substr($description,0,255,'UTF-8');
        else $description=substr($description,0,255);

        $insert=$db->prepare(
            "INSERT INTO billing_charges
             (client_id,contract_id,competency_id,installment_number,installment_count,description,category,amount,due_date,status,paid_at,notes,created_at,updated_at)
             VALUES (?,?,?,?,?,?, 'Mensalidade',?,?, 'open',NULL,?,NOW(),NOW())"
        );
        $insert->execute(array(
            $clientId,$contractId,$competencyId,1,1,$description,$amount,$dueDate,
            'Cobrança mensal restaurada pelo guard de integridade.'
        ));
        $chargeId=(int)$db->lastInsertId();
        $db->prepare("UPDATE billing_competencies SET status='open',updated_at=NOW() WHERE id=?")
            ->execute(array($competencyId));
        $db->commit();

        adm_audit('finance_lab_recurring_charge_repaired','billing_charge',(string)$chargeId,array(
            'client_id'=>$clientId,'contract_id'=>$contractId,'competency_id'=>$competencyId,
            'competence'=>$month,'amount'=>$amount,'due_date'=>$dueDate,'source'=>(string)$source
        ));
        adm_log('FINANCE_RECURRING_INTEGRITY_REPAIRED',array(
            'charge_id'=>$chargeId,'client_id'=>$clientId,'contract_id'=>$contractId,
            'competency_id'=>$competencyId,'competence'=>$month,'due_date'=>$dueDate,'source'=>(string)$source
        ));
        return array('repaired'=>true,'charge_id'=>$chargeId,'due_date'=>$dueDate);
    }catch(Throwable $e){
        if($db->inTransaction()) $db->rollBack();
        adm_log('FINANCE_RECURRING_INTEGRITY_REPAIR_ERROR',array(
            'client_id'=>$clientId,'contract_id'=>$contractId,'competency_id'=>$competencyId,
            'error'=>$e->getMessage(),'source'=>(string)$source
        ));
        return array('repaired'=>false,'reason'=>'exception','error'=>$e->getMessage());
    }
}

function finance_lab_reconcile_recurring_status($contractId,$competenceDate,$source='runtime')
{
    $contractId=(int)$contractId;
    if($contractId<=0) return array('changed'=>0);

    $paidExpr=finance_payment_effective_paid_sql('c','cp');
    $lastPaidExpr=finance_payment_effective_last_paid_sql('c','cp');
    $q=finance_lab_query_all(
        "SELECT c.id,c.amount,c.status,c.paid_at,c.due_date,c.category,c.installment_count,
                ct.billing_day,
                ".$paidExpr." paid_amount,
                ".$lastPaidExpr." last_paid_at
         FROM billing_charges c
         JOIN billing_competencies cp ON cp.id=c.competency_id
         JOIN billing_contracts ct ON ct.id=cp.contract_id
         WHERE cp.contract_id=? AND cp.competence_date=? AND c.status<>'cancelled'",
        array($contractId,$competenceDate)
    );
    if(!$q['ok']) return array('changed'=>0,'error'=>$q['error']);

    $db=adm_db();
    $changed=0;
    foreach($q['rows'] as $charge){
        $chargeId=(int)($charge['id']??0);
        $isMonthly=(string)($charge['category']??'')==='Mensalidade'
            && (int)($charge['installment_count']??1)===1;
        if($chargeId>0 && $isMonthly){
            $billingDay=(int)($charge['billing_day']??0);
            if($billingDay>=1 && $billingDay<=31){
                $expectedDue=finance_lab_recurring_due_date(substr($competenceDate,0,7),$billingDay);
                $currentDue=(string)($charge['due_date']??'');
                if($currentDue!==$expectedDue){
                    $db->prepare("UPDATE billing_charges SET due_date=?,updated_at=NOW() WHERE id=?")
                        ->execute(array($expectedDue,$chargeId));
                    $changed++;
                    adm_audit('finance_lab_recurring_due_date_reconciled','billing_charge',(string)$chargeId,array(
                        'contract_id'=>$contractId,
                        'competence'=>substr($competenceDate,0,7),
                        'from'=>$currentDue,
                        'to'=>$expectedDue,
                        'source'=>(string)$source
                    ));
                    adm_log('FINANCE_RECURRING_DUE_DATE_RECONCILED',array(
                        'charge_id'=>$chargeId,'contract_id'=>$contractId,
                        'competence'=>substr($competenceDate,0,7),
                        'from'=>$currentDue,'to'=>$expectedDue,'source'=>(string)$source
                    ));
                }
            }
        }

        $total=round((float)($charge['amount']??0),2);
        $paid=round((float)($charge['paid_amount']??0),2);
        $expected=$paid<=0.001?'open':(($paid+0.001>=$total)?'paid':'partial');
        $current=(string)($charge['status']??'open');
        if($current===$expected) continue;

        $paidAt=$expected==='paid'?(string)($charge['last_paid_at']??''):null;
        $db->prepare("UPDATE billing_charges SET status=?,paid_at=?,updated_at=NOW() WHERE id=?")
            ->execute(array($expected,$paidAt!==''?$paidAt:null,$chargeId));
        $changed++;
        adm_log('FINANCE_RECURRING_STATUS_RECONCILED',array(
            'charge_id'=>$chargeId,'contract_id'=>$contractId,
            'competence'=>substr($competenceDate,0,7),'from'=>$current,'to'=>$expected,
            'paid_amount'=>$paid,'amount'=>$total,'source'=>(string)$source
        ));
    }

    $cpQ=finance_lab_query_all(
        "SELECT cp.id,
                COUNT(CASE WHEN c.status<>'cancelled' THEN 1 END) charge_count,
                SUM(CASE WHEN c.status='paid' THEN 1 ELSE 0 END) paid_count,
                SUM(CASE WHEN c.status='partial' THEN 1 ELSE 0 END) partial_count
         FROM billing_competencies cp
         LEFT JOIN billing_charges c ON c.competency_id=cp.id
         WHERE cp.contract_id=? AND cp.competence_date=?
         GROUP BY cp.id",
        array($contractId,$competenceDate)
    );
    if($cpQ['ok']&&!empty($cpQ['rows'])){
        $row=$cpQ['rows'][0];
        $count=(int)($row['charge_count']??0);
        $paidCount=(int)($row['paid_count']??0);
        $partialCount=(int)($row['partial_count']??0);
        if($count>0){
            $status=$paidCount===$count?'paid':(($paidCount>0||$partialCount>0)?'partial':'open');
            $db->prepare("UPDATE billing_competencies SET status=?,updated_at=NOW() WHERE id=?")
                ->execute(array($status,(int)$row['id']));
        }
    }

    return array('changed'=>$changed);
}

function finance_lab_auto_generate_recurring($force=false,$source='runtime')
{
    $result = array(
        'ran'=>false,
        'created'=>0,
        'existing'=>0,
        'repaired'=>0,
        'reconciled'=>0,
        'skipped'=>0,
        'errors'=>0,
        'missing_billing_day'=>0,
        'starts_after_due'=>0,
        'ends_before_due'=>0,
        'source'=>(string)$source,
        'competence'=>finance_lab_clock()->format('Y-m')
    );

    if (!finance_lab_table_exists('billing_contracts')
        || !finance_lab_table_exists('billing_clients')
        || !finance_lab_table_exists('billing_competencies')
        || !finance_lab_table_exists('billing_charges')) {
        $result['reason']='table_missing';
        return $result;
    }

    $enabled=(string)adm_setting('billing_recurring_auto_enabled','1');
    if(in_array(strtolower(trim($enabled)),array('0','false','off','no'),true)){
        $result['reason']='disabled';
        return $result;
    }

    $interval=max(15,min(1440,(int)adm_setting('billing_recurring_auto_interval_minutes',360)));
    $clock=finance_lab_clock();
    $last=(string)adm_setting('billing_recurring_auto_last_run','');
    $lastTs=false;
    if($last!==''){
        $lastObj=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$last,new DateTimeZone('America/Sao_Paulo'));
        if($lastObj) $lastTs=$lastObj->getTimestamp();
    }
    if(!$force && $lastTs!==false && $lastTs>($clock->getTimestamp()-($interval*60))){
        $result['reason']='throttled';
        $result['last_at']=$last;
        return $result;
    }

    
    $month=$clock->format('Y-m');
    $competenceDate=$month.'-01';
    $rows=finance_lab_query_all(
        "SELECT ct.*,cl.active client_active,cl.name client_name,cl.company_name
         FROM billing_contracts ct
         JOIN billing_clients cl ON cl.id=ct.client_id
         WHERE ct.status='active'
           AND cl.active=1
           AND ct.monthly_amount>0
         ORDER BY ct.id ASC",
        array()
    );
    if(!$rows['ok']){
        $result['reason']='query_error';
        $result['errors']=1;
        adm_log('FINANCE_RECURRING_AUTO_QUERY_ERROR',array('error'=>$rows['error'],'source'=>$source));
        return $result;
    }

    foreach($rows['rows'] as $contract){
        $contractId=(int)($contract['id']??0);
        $clientId=(int)($contract['client_id']??0);
        $billingDay=(int)($contract['billing_day']??0);
        $amount=round((float)($contract['monthly_amount']??0),2);
        if($contractId<=0 || $clientId<=0 || $amount<=0){
            $result['skipped']++;
            continue;
        }
        if($billingDay<1 || $billingDay>31){
            $result['missing_billing_day']++;
            $result['skipped']++;
            continue;
        }

        $startsOn=trim((string)($contract['starts_on']??''));
        $endsOn=trim((string)($contract['ends_on']??''));
        if($startsOn!=='' && substr($startsOn,0,7)>$month){
            $result['skipped']++;
            continue;
        }
        if($endsOn!=='' && substr($endsOn,0,7)<$month){
            $result['skipped']++;
            continue;
        }

        $dueDate=finance_lab_recurring_due_date($month,$billingDay);
        if($startsOn!=='' && substr($startsOn,0,7)===$month && $startsOn>$dueDate){
            $result['starts_after_due']++;
            $result['skipped']++;
            continue;
        }
        if($endsOn!=='' && substr($endsOn,0,7)===$month && $endsOn<$dueDate){
            $result['ends_before_due']++;
            $result['skipped']++;
            continue;
        }

        $existing=finance_lab_query_value(
            "SELECT COUNT(*) FROM billing_competencies WHERE contract_id=? AND competence_date=?",
            array($contractId,$competenceDate)
        );
        if(!$existing['ok']){
            $result['errors']++;
            adm_log('FINANCE_RECURRING_AUTO_CHECK_ERROR',array(
                'contract_id'=>$contractId,'client_id'=>$clientId,'error'=>$existing['error']
            ));
            continue;
        }
        if((int)$existing['value']>0){
            $result['existing']++;
            $repair=finance_lab_repair_recurring_competency_charge($contract,$competenceDate,$source);
            if(!empty($repair['repaired'])) $result['repaired']++;
            $reconcile=finance_lab_reconcile_recurring_status($contractId,$competenceDate,$source);
            $result['reconciled']+=(int)($reconcile['changed']??0);

            $previousCompetence=$clock->modify('first day of previous month')->format('Y-m-01');
            $previous=finance_lab_reconcile_recurring_status($contractId,$previousCompetence,$source);
            $result['reconciled']+=(int)($previous['changed']??0);
            continue;
        }

        $db=adm_db();
        try{
            $db->beginTransaction();

            $lock=$db->prepare(
                "SELECT id,client_id,title,monthly_amount,billing_day,starts_on,ends_on,status
                 FROM billing_contracts WHERE id=? FOR UPDATE"
            );
            $lock->execute(array($contractId));
            $locked=$lock->fetch();
            if(!$locked || (string)($locked['status']??'')!=='active'){
                $db->rollBack();
                $result['skipped']++;
                continue;
            }

            $dup=$db->prepare("SELECT id FROM billing_competencies WHERE contract_id=? AND competence_date=? LIMIT 1");
            $dup->execute(array($contractId,$competenceDate));
            if($dup->fetchColumn()){
                $db->rollBack();
                $result['existing']++;
                continue;
            }

            $amount=round((float)($locked['monthly_amount']??0),2);
            $billingDay=(int)($locked['billing_day']??0);
            if($amount<=0 || $billingDay<1 || $billingDay>31){
                $db->rollBack();
                $result['skipped']++;
                continue;
            }
            $dueDate=finance_lab_recurring_due_date($month,$billingDay);

            $insertCompetency=$db->prepare(
                "INSERT INTO billing_competencies
                 (client_id,contract_id,competence_date,expected_amount,status,notes,created_at,updated_at)
                 VALUES (?,?,?,?, 'open',?,NOW(),NOW())"
            );
            $insertCompetency->execute(array(
                $clientId,$contractId,$competenceDate,$amount,
                'Gerada automaticamente pelo contrato recorrente.'
            ));
            $competencyId=(int)$db->lastInsertId();

            $monthLabel=date('m/Y',strtotime($competenceDate));
            $description='Mensalidade '.(string)($locked['title']??'Contrato')
                .' · '.$monthLabel.' · Parcela 1/1';
            if(function_exists('mb_substr')) $description=mb_substr($description,0,255,'UTF-8');
            else $description=substr($description,0,255);

            $insertCharge=$db->prepare(
                "INSERT INTO billing_charges
                 (client_id,contract_id,competency_id,installment_number,installment_count,description,category,amount,due_date,status,paid_at,notes,created_at,updated_at)
                 VALUES (?,?,?,?,?,?, 'Mensalidade',?,?, 'open',NULL,?,NOW(),NOW())"
            );
            $insertCharge->execute(array(
                $clientId,$contractId,$competencyId,1,1,$description,$amount,$dueDate,
                'Cobrança mensal automática.'
            ));
            $chargeId=(int)$db->lastInsertId();
            $db->commit();

            $result['created']++;
            adm_audit('finance_lab_recurring_charge_created','billing_charge',(string)$chargeId,array(
                'client_id'=>$clientId,
                'contract_id'=>$contractId,
                'competency_id'=>$competencyId,
                'competence'=>$month,
                'amount'=>$amount,
                'due_date'=>$dueDate,
                'source'=>(string)$source
            ));
            adm_log('FINANCE_RECURRING_CHARGE_CREATED',array(
                'charge_id'=>$chargeId,'client_id'=>$clientId,'contract_id'=>$contractId,
                'competence'=>$month,'amount'=>$amount,'due_date'=>$dueDate,'source'=>$source
            ));
        }catch(Throwable $e){
            if($db->inTransaction()) $db->rollBack();
            if((string)$e->getCode()==='23000'){
                $result['existing']++;
            }else{
                $result['errors']++;
                adm_log('FINANCE_RECURRING_AUTO_CREATE_ERROR',array(
                    'contract_id'=>$contractId,'client_id'=>$clientId,'error'=>$e->getMessage(),'source'=>$source
                ));
            }
        }
    }

    $now=finance_lab_clock()->format('Y-m-d H:i:s');
    adm_set_setting('billing_recurring_auto_last_run',$now);
    $result['ran']=true;
    $result['last_at']=$now;
    adm_log('FINANCE_RECURRING_AUTO_RUN',$result);
    return $result;
}

function finance_lab_save_competency($input)
{
    if (!finance_lab_table_exists('billing_competencies') || !finance_lab_table_exists('billing_charges')) {
        throw new RuntimeException('A estrutura de cobrancas ainda nao esta disponivel.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    $contractId = (int)($input['contract_id'] ?? 0);
    if ($clientId <= 0 || $contractId <= 0) {
        throw new RuntimeException('Selecione um contrato valido.');
    }

    $q = finance_lab_query_all(
        "SELECT * FROM billing_contracts WHERE id=? AND client_id=? LIMIT 1",
        array($contractId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) {
        throw new RuntimeException('Contrato nao encontrado para este cliente.');
    }
    $contract = $q['rows'][0];

    if ((string)($contract['status'] ?? '') !== 'active') {
        throw new RuntimeException('Ative o contrato antes de gerar uma cobranca.');
    }

    $expected = round((float)($contract['monthly_amount'] ?? 0), 2);
    if ($expected <= 0) {
        throw new RuntimeException('O contrato precisa ter valor mensal maior que zero.');
    }

    $competenceDate = finance_lab_competence_date($input['competence_month'] ?? '');
    $competenceMonth = substr($competenceDate,0,7);

    $startsOn = trim((string)($contract['starts_on'] ?? ''));
    if ($startsOn !== '' && substr($startsOn,0,7) > $competenceMonth) {
        throw new RuntimeException('A competencia nao pode ser anterior ao inicio do contrato.');
    }
    $endsOn = trim((string)($contract['ends_on'] ?? ''));
    if ($endsOn !== '' && substr($endsOn,0,7) < $competenceMonth) {
        throw new RuntimeException('A competencia esta depois do fim do contrato.');
    }

    $exists = finance_lab_query_value(
        "SELECT COUNT(*) FROM billing_competencies WHERE contract_id=? AND competence_date=?",
        array($contractId,$competenceDate)
    );
    if (!$exists['ok']) {
        throw new RuntimeException('Nao foi possivel verificar a competencia existente.');
    }
    if ((int)$exists['value'] > 0) {
        throw new RuntimeException('Este contrato ja possui cobranca para esta competencia.');
    }

    $amountInputs = $input['installment_amount'] ?? array();
    $dueInputs = $input['installment_due'] ?? array();
    if (!is_array($amountInputs) || !is_array($dueInputs)) {
        throw new RuntimeException('Informe as parcelas da cobranca.');
    }

    $amountInputs = array_values($amountInputs);
    $dueInputs = array_values($dueInputs);
    if (!$amountInputs || count($amountInputs) !== count($dueInputs)) {
        throw new RuntimeException('Cada parcela precisa ter valor e vencimento.');
    }
    if (count($amountInputs) > 12) {
        throw new RuntimeException('Use no maximo 12 parcelas por competencia.');
    }

    $installments = array();
    $sumCents = 0;
    foreach ($amountInputs as $index=>$rawAmount) {
        $amount = finance_lab_parse_installment_amount($rawAmount);
        $due = trim((string)($dueInputs[$index] ?? ''));
        if ($due === '' || !finance_lab_valid_date($due)) {
            throw new RuntimeException('Informe um vencimento valido para todas as parcelas.');
        }
        $cents = (int)round($amount * 100);
        $sumCents += $cents;
        $installments[] = array(
            'amount'=>$cents / 100,
            'due_date'=>$due
        );
    }

    $expectedCents = (int)round($expected * 100);
    if ($sumCents !== $expectedCents) {
        throw new RuntimeException(
            'A soma das parcelas precisa ser exatamente ' . finance_lab_money($expected)
            . '. Soma atual: ' . finance_lab_money($sumCents / 100) . '.'
        );
    }

    $db = adm_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare(
            "INSERT INTO billing_competencies
            (client_id,contract_id,competence_date,expected_amount,status,notes,created_at,updated_at)
            VALUES (?,?,?,?, 'open',NULL,NOW(),NOW())"
        );
        $st->execute(array($clientId,$contractId,$competenceDate,$expected));
        $competencyId = (int)$db->lastInsertId();

        $count = count($installments);
        $monthLabel = date('m/Y',strtotime($competenceDate));
        $chargeInsert = $db->prepare(
            "INSERT INTO billing_charges
            (client_id,contract_id,competency_id,installment_number,installment_count,description,category,amount,due_date,status,paid_at,notes,created_at,updated_at)
            VALUES (?,?,?,?,?,?, 'Mensalidade',?,?, 'open',NULL,NULL,NOW(),NOW())"
        );

        foreach ($installments as $index=>$installment) {
            $number = $index + 1;
            $description = 'Mensalidade ' . (string)($contract['title'] ?? 'Contrato')
                . ' · ' . $monthLabel
                . ' · Parcela ' . $number . '/' . $count;
            if (function_exists('mb_substr')) {
                $description = mb_substr($description,0,255,'UTF-8');
            } else {
                $description = substr($description,0,255);
            }

            $chargeInsert->execute(array(
                $clientId,
                $contractId,
                $competencyId,
                $number,
                $count,
                $description,
                $installment['amount'],
                $installment['due_date']
            ));
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_competency_created','billing_competency',(string)$competencyId,array(
        'client_id'=>$clientId,
        'contract_id'=>$contractId,
        'competence'=>$competenceMonth,
        'expected_amount'=>$expected,
        'installments'=>$installments,
        'source'=>'finance_lab_v4.25.7'
    ));
    adm_log('FINANCE_LAB_COMPETENCY_CREATED',array(
        'competency_id'=>$competencyId,
        'client_id'=>$clientId,
        'contract_id'=>$contractId,
        'competence'=>$competenceMonth,
        'amount'=>$expected,
        'installment_count'=>count($installments)
    ));

    return $competencyId;
}

function finance_lab_one_off_types()
{
    return array(
        'extra_service'=>'Serviço extra',
        'project'=>'Projeto avulso',
        'bonus'=>'Bônus',
        'adjustment'=>'Ajuste/Crédito',
        'other'=>'Outro'
    );
}

function finance_lab_payment_method_by_id($methodId)
{
    $methodId = (int)$methodId;
    if ($methodId <= 0 || !finance_lab_table_exists('billing_payment_methods')) return null;

    $q = finance_lab_query_all(
        "SELECT * FROM billing_payment_methods WHERE id=? AND active=1 LIMIT 1",
        array($methodId)
    );
    if (!$q['ok'] || !$q['rows']) return null;
    return $q['rows'][0];
}

function finance_lab_save_one_off($input)
{
    if (!finance_lab_table_exists('billing_one_offs') || !finance_lab_table_exists('billing_charges')) {
        throw new RuntimeException('Lancamentos avulsos ainda nao estao disponiveis.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    if ($clientId <= 0) throw new RuntimeException('Cliente invalido.');

    $clientQ = finance_lab_query_value("SELECT COUNT(*) FROM billing_clients WHERE id=?", array($clientId));
    if (!$clientQ['ok'] || (int)$clientQ['value'] !== 1) throw new RuntimeException('Cliente nao encontrado.');

    $sourceClientId = (int)($input['source_client_id'] ?? 0);
    if ($sourceClientId > 0) {
        $sourceQ = finance_lab_query_value("SELECT COUNT(*) FROM billing_clients WHERE id=?", array($sourceClientId));
        if (!$sourceQ['ok'] || (int)$sourceQ['value'] !== 1) throw new RuntimeException('Empresa de origem nao encontrada.');
    }

    $types = finance_lab_one_off_types();
    $type = trim((string)($input['entry_type'] ?? ''));
    if (!isset($types[$type])) throw new RuntimeException('Selecione um tipo de lancamento valido.');

    $title = trim((string)($input['title'] ?? ''));
    if ($title === '' || strlen($title) > 190) throw new RuntimeException('Informe um titulo valido para o lancamento.');

    $description = trim((string)($input['description'] ?? ''));
    $amount = finance_lab_parse_money($input['amount'] ?? '');
    if ($amount <= 0) throw new RuntimeException('O valor do lancamento precisa ser maior que zero.');

    $competenceDate = finance_lab_competence_date($input['competence_month'] ?? '');
    $dueDate = trim((string)($input['due_date'] ?? ''));
    if ($dueDate === '' || !finance_lab_valid_date($dueDate)) throw new RuntimeException('Informe um vencimento valido.');

    $receivedNow = (string)($input['received_now'] ?? '0') === '1';
    $paymentMethod = null;
    $paidOn = null;
    if ($receivedNow) {
        $paymentMethod = finance_lab_payment_method_by_id((int)($input['payment_method_id'] ?? 0));
        if (!$paymentMethod) throw new RuntimeException('Selecione uma forma de pagamento ativa.');

        $paidOn = trim((string)($input['paid_on'] ?? date('Y-m-d')));
        if (!finance_lab_valid_date($paidOn)) throw new RuntimeException('Informe uma data de recebimento valida.');
    }

    $db = adm_db();
    $db->beginTransaction();
    try {
        $oneOffStatus = $receivedNow ? 'paid' : 'open';
        $st = $db->prepare(
            "INSERT INTO billing_one_offs
            (client_id,source_client_id,charge_id,entry_type,title,description,competence_date,amount,due_date,status,created_at,updated_at)
            VALUES (?,?,NULL,?,?,?,?,?,?,?,NOW(),NOW())"
        );
        $st->execute(array(
            $clientId,
            $sourceClientId > 0 ? $sourceClientId : null,
            $type,
            $title,
            $description,
            $competenceDate,
            $amount,
            $dueDate,
            $oneOffStatus
        ));
        $oneOffId = (int)$db->lastInsertId();

        $chargeDescription = $types[$type] . ' · ' . $title;
        if (function_exists('mb_substr')) $chargeDescription = mb_substr($chargeDescription,0,255,'UTF-8');
        else $chargeDescription = substr($chargeDescription,0,255);

        $paidAt = $receivedNow ? ($paidOn . ' 12:00:00') : null;
        $charge = $db->prepare(
            "INSERT INTO billing_charges
            (client_id,contract_id,competency_id,one_off_id,installment_number,installment_count,description,category,amount,due_date,status,paid_at,notes,created_at,updated_at)
            VALUES (?,NULL,NULL,?,NULL,NULL,?,?,?,?,?,?,?,NOW(),NOW())"
        );
        $charge->execute(array(
            $clientId,
            $oneOffId,
            $chargeDescription,
            $types[$type],
            $amount,
            $dueDate,
            $receivedNow ? 'paid' : 'open',
            $paidAt,
            $description !== '' ? $description : null
        ));
        $chargeId = (int)$db->lastInsertId();

        $db->prepare("UPDATE billing_one_offs SET charge_id=? WHERE id=?")
            ->execute(array($chargeId,$oneOffId));

        $paymentId = null;
        if ($receivedNow) {
            $methodLabel = trim((string)($paymentMethod['label'] ?? 'Recebimento avulso'));
            $pay = $db->prepare(
                "INSERT INTO billing_payments
                (charge_id,client_id,proof_id,payment_method_id,amount,method,reference,notes,paid_at,created_at)
                VALUES (?,?,NULL,?,?,?,?,?,?,NOW())"
            );
            $pay->execute(array(
                $chargeId,
                $clientId,
                (int)$paymentMethod['id'],
                $amount,
                $methodLabel,
                'Lancamento avulso #' . $oneOffId,
                $description !== '' ? $description : null,
                $paidAt
            ));
            $paymentId = (int)$db->lastInsertId();
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_one_off_created','billing_one_off',(string)$oneOffId,array(
        'client_id'=>$clientId,
        'source_client_id'=>$sourceClientId > 0 ? $sourceClientId : null,
        'entry_type'=>$type,
        'title'=>$title,
        'amount'=>$amount,
        'competence'=>substr($competenceDate,0,7),
        'received_now'=>$receivedNow,
        'payment_id'=>$paymentId,
        'source'=>'finance_lab_v4.25.11'
    ));
    adm_log('FINANCE_LAB_ONE_OFF_CREATED',array(
        'one_off_id'=>$oneOffId,
        'client_id'=>$clientId,
        'source_client_id'=>$sourceClientId > 0 ? $sourceClientId : null,
        'entry_type'=>$type,
        'amount'=>$amount,
        'received_now'=>$receivedNow
    ));

    return $oneOffId;
}

function finance_lab_update_one_off($input)
{
    if (!finance_lab_table_exists('billing_one_offs') || !finance_lab_table_exists('billing_charges')) {
        throw new RuntimeException('Lancamentos avulsos ainda nao estao disponiveis.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    $oneOffId = (int)($input['one_off_id'] ?? 0);
    if ($clientId <= 0 || $oneOffId <= 0) throw new RuntimeException('Lancamento avulso invalido.');

    $q = finance_lab_query_all(
        "SELECT o.*,c.status charge_status,c.paid_at charge_paid_at,
                COALESCE((SELECT SUM(p.amount) FROM billing_payments p WHERE p.charge_id=c.id),0) paid_amount,
                (SELECT MAX(p2.paid_at) FROM billing_payments p2 WHERE p2.charge_id=c.id) last_paid_at
         FROM billing_one_offs o
         JOIN billing_charges c ON c.id=o.charge_id
         WHERE o.id=? AND o.client_id=? LIMIT 1",
        array($oneOffId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) throw new RuntimeException('Lancamento avulso nao encontrado.');
    $current = $q['rows'][0];
    if ((string)($current['charge_status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Lancamentos cancelados nao podem ser editados.');
    }

    $sourceClientId = (int)($input['source_client_id'] ?? 0);
    if ($sourceClientId > 0) {
        $sourceQ = finance_lab_query_value("SELECT COUNT(*) FROM billing_clients WHERE id=?", array($sourceClientId));
        if (!$sourceQ['ok'] || (int)$sourceQ['value'] !== 1) throw new RuntimeException('Empresa de origem nao encontrada.');
    }

    $types = finance_lab_one_off_types();
    $type = trim((string)($input['entry_type'] ?? ''));
    if (!isset($types[$type])) throw new RuntimeException('Selecione um tipo de lancamento valido.');

    $title = trim((string)($input['title'] ?? ''));
    if ($title === '' || strlen($title) > 190) throw new RuntimeException('Informe um titulo valido para o lancamento.');

    $description = trim((string)($input['description'] ?? ''));
    $amount = finance_lab_parse_money($input['amount'] ?? '');
    if ($amount <= 0) throw new RuntimeException('O valor do lancamento precisa ser maior que zero.');

    $paidAmount = (float)($current['paid_amount'] ?? 0);
    if ($amount + 0.001 < $paidAmount) {
        throw new RuntimeException('O valor nao pode ser menor que o total ja recebido de '.finance_lab_money($paidAmount).'.');
    }

    $competenceDate = finance_lab_competence_date($input['competence_month'] ?? '');
    $dueDate = trim((string)($input['due_date'] ?? ''));
    if ($dueDate === '' || !finance_lab_valid_date($dueDate)) throw new RuntimeException('Informe um vencimento valido.');

    if ($paidAmount <= 0.001) {
        $newStatus = 'open';
        $paidAt = null;
    } elseif ($paidAmount + 0.001 >= $amount) {
        $newStatus = 'paid';
        $paidAt = (string)(($current['last_paid_at'] ?? '') ?: ($current['charge_paid_at'] ?? ''));
        if ($paidAt === '') $paidAt = null;
    } else {
        $newStatus = 'partial';
        $paidAt = null;
    }

    $chargeDescription = $types[$type] . ' · ' . $title;
    if (function_exists('mb_substr')) $chargeDescription = mb_substr($chargeDescription,0,255,'UTF-8');
    else $chargeDescription = substr($chargeDescription,0,255);

    $db = adm_db();
    $db->beginTransaction();
    try {
        $db->prepare(
            "UPDATE billing_one_offs
             SET source_client_id=?,entry_type=?,title=?,description=?,competence_date=?,amount=?,due_date=?,status=?,updated_at=NOW()
             WHERE id=? AND client_id=?"
        )->execute(array(
            $sourceClientId > 0 ? $sourceClientId : null,
            $type,$title,$description,$competenceDate,$amount,$dueDate,$newStatus,$oneOffId,$clientId
        ));

        $db->prepare(
            "UPDATE billing_charges
             SET description=?,category=?,amount=?,due_date=?,status=?,paid_at=?,notes=?,updated_at=NOW()
             WHERE id=? AND client_id=?"
        )->execute(array(
            $chargeDescription,$types[$type],$amount,$dueDate,$newStatus,$paidAt,
            $description !== '' ? $description : null,
            (int)$current['charge_id'],$clientId
        ));

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_one_off_updated','billing_one_off',(string)$oneOffId,array(
        'client_id'=>$clientId,
        'source_client_id'=>$sourceClientId > 0 ? $sourceClientId : null,
        'entry_type'=>$type,
        'title'=>$title,
        'amount'=>$amount,
        'paid_amount'=>$paidAmount,
        'competence'=>substr($competenceDate,0,7),
        'status'=>$newStatus,
        'source'=>'finance_lab_v4.25.19'
    ));
    adm_log('FINANCE_LAB_ONE_OFF_UPDATED',array(
        'one_off_id'=>$oneOffId,
        'client_id'=>$clientId,
        'source_client_id'=>$sourceClientId > 0 ? $sourceClientId : null,
        'amount'=>$amount,
        'paid_amount'=>$paidAmount,
        'status'=>$newStatus
    ));
}

function finance_lab_receive_one_off($input)
{
    if (!finance_lab_table_exists('billing_one_offs') || !finance_lab_table_exists('billing_payments')) {
        throw new RuntimeException('Recebimento avulso ainda nao esta disponivel.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    $oneOffId = (int)($input['one_off_id'] ?? 0);
    if ($clientId <= 0 || $oneOffId <= 0) throw new RuntimeException('Lancamento avulso invalido.');

    $q = finance_lab_query_all(
        "SELECT o.*,c.amount charge_amount,c.status charge_status
         FROM billing_one_offs o
         JOIN billing_charges c ON c.id=o.charge_id
         WHERE o.id=? AND o.client_id=? LIMIT 1",
        array($oneOffId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) throw new RuntimeException('Lancamento avulso nao encontrado.');
    $oneOff = $q['rows'][0];
    if ((string)$oneOff['charge_status'] === 'cancelled') throw new RuntimeException('Este lancamento esta cancelado.');

    $method = finance_lab_payment_method_by_id((int)($input['payment_method_id'] ?? 0));
    if (!$method) throw new RuntimeException('Selecione uma forma de pagamento ativa.');

    $paidOn = trim((string)($input['paid_on'] ?? date('Y-m-d')));
    if (!finance_lab_valid_date($paidOn)) throw new RuntimeException('Informe uma data de recebimento valida.');

    $amount = finance_lab_parse_money($input['amount_received'] ?? '');
    if ($amount <= 0) throw new RuntimeException('Informe o valor recebido.');

    $notes = trim((string)($input['notes'] ?? ''));
    $paidAt = $paidOn . ' 12:00:00';

    $db = adm_db();
    $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT amount,status FROM billing_charges WHERE id=? FOR UPDATE");
        $lock->execute(array((int)$oneOff['charge_id']));
        $charge = $lock->fetch();
        if (!$charge) throw new RuntimeException('Cobranca do lancamento nao encontrada.');
        if ((string)$charge['status'] === 'cancelled') throw new RuntimeException('Este lancamento esta cancelado.');

        $paidQ = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM billing_payments WHERE charge_id=?");
        $paidQ->execute(array((int)$oneOff['charge_id']));
        $alreadyPaid = round((float)$paidQ->fetchColumn(),2);
        $total = round((float)$charge['amount'],2);
        $remaining = round($total - $alreadyPaid,2);

        if ($remaining <= 0) throw new RuntimeException('Este lancamento ja esta quitado.');
        if ($amount > $remaining + 0.001) {
            throw new RuntimeException('O valor recebido excede o saldo de '.finance_lab_money($remaining).'.');
        }

        $methodLabel = trim((string)($method['label'] ?? 'Recebimento avulso'));
        $pay = $db->prepare(
            "INSERT INTO billing_payments
            (charge_id,client_id,proof_id,payment_method_id,amount,method,reference,notes,paid_at,created_at)
            VALUES (?,?,NULL,?,?,?,?,?,?,NOW())"
        );
        $pay->execute(array(
            (int)$oneOff['charge_id'],
            $clientId,
            (int)$method['id'],
            $amount,
            $methodLabel,
            'Lancamento avulso #' . $oneOffId,
            $notes !== '' ? $notes : null,
            $paidAt
        ));
        $paymentId = (int)$db->lastInsertId();

        $newPaid = round($alreadyPaid + $amount,2);
        $newStatus = ($newPaid + 0.001 >= $total) ? 'paid' : 'partial';

        $db->prepare("UPDATE billing_charges SET status=?,paid_at=?,updated_at=NOW() WHERE id=?")
            ->execute(array($newStatus,$newStatus === 'paid' ? $paidAt : null,(int)$oneOff['charge_id']));
        $db->prepare("UPDATE billing_one_offs SET status=?,updated_at=NOW() WHERE id=?")
            ->execute(array($newStatus,$oneOffId));

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_one_off_received','billing_payment',(string)$paymentId,array(
        'one_off_id'=>$oneOffId,
        'client_id'=>$clientId,
        'amount'=>$amount,
        'paid_on'=>$paidOn,
        'source'=>'finance_lab_v4.25.11'
    ));
    adm_log('FINANCE_LAB_ONE_OFF_RECEIVED',array(
        'one_off_id'=>$oneOffId,
        'payment_id'=>$paymentId,
        'client_id'=>$clientId,
        'amount'=>$amount
    ));

    return $paymentId;
}

function finance_lab_payment_method_types()
{
    return array(
        'pix'=>'PIX',
        'bank_transfer'=>'Transferencia bancaria',
        'mercado_pago'=>'Mercado Pago'
    );
}

function finance_lab_save_payment_method($input)
{
    if (!finance_lab_table_exists('billing_payment_methods')) {
        throw new RuntimeException('A tabela de formas de pagamento ainda nao esta disponivel.');
    }

    $id = (int)($input['payment_method_id'] ?? 0);
    $types = finance_lab_payment_method_types();
    $type = trim((string)($input['method_type'] ?? ''));
    $label = trim((string)($input['label'] ?? ''));
    $recipient = trim((string)($input['recipient_name'] ?? ''));
    $bank = trim((string)($input['bank_name'] ?? ''));
    $agency = trim((string)($input['agency'] ?? ''));
    $account = trim((string)($input['account_number'] ?? ''));
    $accountType = trim((string)($input['account_type'] ?? ''));
    $pixKey = trim((string)($input['pix_key'] ?? ''));
    $pixType = trim((string)($input['pix_key_type'] ?? ''));
    $paymentUrl = trim((string)($input['payment_url'] ?? ''));
    $instructions = trim((string)($input['instructions'] ?? ''));
    $active = (string)($input['active'] ?? '1') === '0' ? 0 : 1;

    if ($label === '' || strlen($label) > 190) {
        throw new RuntimeException('Informe um nome valido para a forma de pagamento.');
    }
    if (!isset($types[$type])) {
        throw new RuntimeException('Selecione uma forma de pagamento valida.');
    }
    if ($type === 'pix' && $pixKey === '') {
        throw new RuntimeException('Informe a chave PIX.');
    }
    if ($type === 'bank_transfer' && ($bank === '' || $account === '')) {
        throw new RuntimeException('Informe banco e conta para transferencia.');
    }
    if ($type === 'mercado_pago' && $paymentUrl === '') {
        throw new RuntimeException('Informe o link de pagamento do Mercado Pago.');
    }
    if ($paymentUrl !== '') {
        if (!filter_var($paymentUrl, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Informe um link de pagamento valido.');
        }
        $scheme = strtolower((string)parse_url($paymentUrl, PHP_URL_SCHEME));
        if ($scheme !== 'https') {
            throw new RuntimeException('O link de pagamento precisa usar HTTPS.');
        }
    }

    $before = null;
    if ($id > 0) {
        $q = finance_lab_query_all("SELECT * FROM billing_payment_methods WHERE id=? LIMIT 1", array($id));
        if (!$q['ok'] || !$q['rows']) {
            throw new RuntimeException('Forma de pagamento nao encontrada.');
        }
        $rowBefore = $q['rows'][0];
        $before = array(
            'label'=>(string)($rowBefore['label'] ?? ''),
            'method_type'=>(string)($rowBefore['method_type'] ?? ''),
            'recipient_name'=>(string)($rowBefore['recipient_name'] ?? ''),
            'bank_name'=>(string)($rowBefore['bank_name'] ?? ''),
            'active'=>(int)($rowBefore['active'] ?? 0)
        );
        $st = adm_db()->prepare(
            "UPDATE billing_payment_methods
             SET label=?,method_type=?,recipient_name=?,bank_name=?,agency=?,account_number=?,account_type=?,pix_key=?,pix_key_type=?,payment_url=?,instructions=?,active=?,updated_at=NOW()
             WHERE id=?"
        );
        $st->execute(array($label,$type,$recipient,$bank,$agency,$account,$accountType,$pixKey,$pixType,$paymentUrl,$instructions,$active,$id));
        $event = 'finance_lab_payment_method_updated';
    } else {
        $st = adm_db()->prepare(
            "INSERT INTO billing_payment_methods
            (label,method_type,recipient_name,bank_name,agency,account_number,account_type,pix_key,pix_key_type,payment_url,instructions,active,sort_order,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,NOW(),NOW())"
        );
        $st->execute(array($label,$type,$recipient,$bank,$agency,$account,$accountType,$pixKey,$pixType,$paymentUrl,$instructions,$active));
        $id = (int)adm_db()->lastInsertId();
        $event = 'finance_lab_payment_method_created';
    }

    adm_audit($event,'billing_payment_method',(string)$id,array(
        'before'=>$before,
        'after'=>array(
            'label'=>$label,
            'method_type'=>$type,
            'recipient_name'=>$recipient,
            'bank_name'=>$bank,
            'agency'=>$agency,
            'account_number'=>$account,
            'account_type'=>$accountType,
            'pix_key_type'=>$pixType,
            'payment_url'=>$paymentUrl,
            'active'=>$active
        ),
        'source'=>'finance_lab_v4.25.24'
    ));
    adm_log('FINANCE_LAB_PAYMENT_METHOD_SAVED',array('payment_method_id'=>$id,'type'=>$type,'active'=>$active));

    return $id;
}

function finance_lab_public_base_url()
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'cotativa.com');
    if (!preg_match('/^[A-Za-z0-9.-]+(?::[0-9]+)?$/', $host)) {
        $host = 'cotativa.com';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || preg_match('/(^|\.)cotativa\.com(?::[0-9]+)?$/i',$host);
    return ($https ? 'https' : 'http') . '://' . $host;
}

function finance_lab_create_share_link($input)
{
    if (!finance_lab_table_exists('billing_share_links') || !finance_lab_table_exists('billing_payment_methods')) {
        throw new RuntimeException('O portal de pagamento ainda nao esta disponivel.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    $competencyId = (int)($input['competency_id'] ?? 0);
    if ($clientId <= 0 || $competencyId <= 0) {
        throw new RuntimeException('Cobranca invalida.');
    }

    $q = finance_lab_query_all(
        "SELECT cp.*,c.name client_name,c.company_name,c.email,c.whatsapp
         FROM billing_competencies cp
         JOIN billing_clients c ON c.id=cp.client_id
         WHERE cp.id=? AND cp.client_id=? LIMIT 1",
        array($competencyId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) {
        throw new RuntimeException('Competencia nao encontrada para este cliente.');
    }
    $competency = $q['rows'][0];

    $activeMethods = finance_lab_query_value("SELECT COUNT(*) FROM billing_payment_methods WHERE active=1", array());
    if (!$activeMethods['ok'] || (int)$activeMethods['value'] < 1) {
        throw new RuntimeException('Cadastre pelo menos uma forma de pagamento ativa antes de gerar o link.');
    }

    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256',$token);
    $expiresAt = date('Y-m-d H:i:s', strtotime('+30 days'));

    $st = adm_db()->prepare(
        "INSERT INTO billing_share_links
        (client_id,competency_id,token_hash,expires_at,selected_payment_method_id,selected_at,first_viewed_at,last_viewed_at,revoked_at,created_at)
        VALUES (?,?,?, ?,NULL,NULL,NULL,NULL,NULL,NOW())"
    );
    $st->execute(array($clientId,$competencyId,$hash,$expiresAt));
    $shareId = (int)adm_db()->lastInsertId();

    $url = finance_lab_public_base_url() . '/pagamento.php?t=' . rawurlencode($token);

    adm_audit('finance_lab_share_link_created','billing_share_link',(string)$shareId,array(
        'client_id'=>$clientId,
        'competency_id'=>$competencyId,
        'expires_at'=>$expiresAt,
        'source'=>'finance_lab_v4.25.8'
    ));
    adm_log('FINANCE_LAB_SHARE_LINK_CREATED',array(
        'share_id'=>$shareId,
        'client_id'=>$clientId,
        'competency_id'=>$competencyId,
        'expires_at'=>$expiresAt
    ));

    return array(
        'id'=>$shareId,
        'client_id'=>$clientId,
        'competency_id'=>$competencyId,
        'url'=>$url,
        'expires_at'=>$expiresAt,
        'client_name'=>(string)($competency['client_name'] ?? ''),
        'company_name'=>(string)($competency['company_name'] ?? ''),
        'email'=>(string)($competency['email'] ?? ''),
        'whatsapp'=>(string)($competency['whatsapp'] ?? ''),
        'amount'=>(float)($competency['expected_amount'] ?? 0),
        'competence'=>(string)($competency['competence_date'] ?? '')
    );
}

function finance_lab_render_payment_methods($snapshot)
{
    $types = finance_lab_payment_method_types();
    $error = (string)($_SESSION['finance_lab_method_error'] ?? '');
    $old = is_array($_SESSION['finance_lab_method_old'] ?? null) ? $_SESSION['finance_lab_method_old'] : array();
    unset($_SESSION['finance_lab_method_error'], $_SESSION['finance_lab_method_old']);

    $editId = (int)($_GET['edit_method'] ?? 0);
    $editing = null;
    if ($editId > 0) {
        foreach ($snapshot['payment_methods'] as $candidate) {
            if ((int)$candidate['id'] === $editId) {
                $editing = $candidate;
                break;
            }
        }
    }
    if ($editing && !$old) $old = $editing;

    echo '<section class="fl-card" id="finance-payment-methods">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">RECEBIMENTO</span><h2>Formas de pagamento</h2><p>Cadastre as opcoes que o cliente podera escolher na pagina segura da cobranca.</p></div><strong class="fl-count">'.count($snapshot['payment_methods']).'</strong></div>';

    if ((string)($_GET['method_saved'] ?? '') === '1') {
        echo '<div class="fl-success">Forma de pagamento salva com sucesso.</div>';
    }
    if ($error !== '') echo '<div class="fl-errors"><p>'.finance_lab_e($error).'</p></div>';

    $open = $editing || $error !== '' || !$snapshot['payment_methods'] || (string)($_GET['new_method'] ?? '') === '1';
    echo '<details class="fl-create"'.($open?' open':'').'>';
    echo '<summary>'.($editing ? 'Editar forma de pagamento #'.(int)$editing['id'] : '+ Nova forma de pagamento').'</summary>';
    echo '<form method="post" class="fl-client-form" data-payment-method-form>';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
    echo '<input type="hidden" name="action" value="finance_lab_payment_method_save">';
    if ($editing) echo '<input type="hidden" name="payment_method_id" value="'.(int)$editing['id'].'">';

    $selectedType = (string)($old['method_type'] ?? 'pix');
    echo '<div class="fl-form-grid">';
    echo '<label><span>Nome *</span><input name="label" required maxlength="190" value="'.finance_lab_e($old['label'] ?? '').'" placeholder="Ex.: PIX Cotativa"></label>';
    echo '<label><span>Tipo *</span><select name="method_type" required data-payment-method-type>';
    foreach ($types as $value=>$label) echo '<option value="'.finance_lab_e($value).'"'.($selectedType===$value?' selected':'').'>'.finance_lab_e($label).'</option>';
    echo '</select></label>';
    echo '<label><span>Favorecido</span><input name="recipient_name" maxlength="190" value="'.finance_lab_e($old['recipient_name'] ?? '').'"></label>';
    echo '<label><span>Status</span><select name="active"><option value="1"'.((string)($old['active'] ?? '1')!=='0'?' selected':'').'>Ativa</option><option value="0"'.((string)($old['active'] ?? '1')==='0'?' selected':'').'>Inativa</option></select></label>';
    echo '</div>';

    echo '<div class="fl-method-fields" data-method-fields="pix">';
    echo '<div class="fl-form-grid"><label><span>Tipo da chave PIX</span><input name="pix_key_type" maxlength="80" value="'.finance_lab_e($old['pix_key_type'] ?? '').'" placeholder="CPF, CNPJ, e-mail, telefone ou aleatoria"></label><label><span>Chave PIX</span><input name="pix_key" maxlength="255" value="'.finance_lab_e($old['pix_key'] ?? '').'"></label></div>';
    echo '</div>';

    echo '<div class="fl-method-fields" data-method-fields="bank_transfer">';
    echo '<div class="fl-form-grid"><label><span>Banco</span><input name="bank_name" maxlength="190" value="'.finance_lab_e($old['bank_name'] ?? '').'"></label><label><span>Agencia</span><input name="agency" maxlength="80" value="'.finance_lab_e($old['agency'] ?? '').'"></label><label><span>Conta</span><input name="account_number" maxlength="120" value="'.finance_lab_e($old['account_number'] ?? '').'"></label><label><span>Tipo de conta</span><input name="account_type" maxlength="80" value="'.finance_lab_e($old['account_type'] ?? '').'" placeholder="Corrente, pagamento..."></label></div>';
    echo '</div>';

    echo '<div class="fl-method-fields" data-method-fields="mercado_pago">';
    echo '<label class="fl-full"><span>Link de pagamento Mercado Pago</span><input type="url" name="payment_url" maxlength="500" value="'.finance_lab_e($old['payment_url'] ?? '').'" placeholder="https://..."></label>';
    echo '</div>';

    echo '<label class="fl-full"><span>Instrucoes ao cliente</span><textarea name="instructions" rows="3">'.finance_lab_e($old['instructions'] ?? '').'</textarea></label>';
    echo '<div class="fl-form-actions"><button type="submit">'.($editing?'Salvar alteracoes':'Salvar forma de pagamento').'</button>';
    if ($editing) echo '<a class="fl-cancel-edit" href="/admin/billing-lab.php">Cancelar edicao</a>';
    echo '<small>Nao armazene senha, token ou segredo bancario aqui.</small></div>';
    echo '</form></details>';

    echo '<div class="fl-method-list">';
    if (!$snapshot['payment_methods']) echo '<div class="fl-empty">Nenhuma forma de pagamento cadastrada ainda.</div>';
    foreach ($snapshot['payment_methods'] as $method) {
        $typeLabel = $types[(string)$method['method_type']] ?? (string)$method['method_type'];
        echo '<article class="fl-method-card"><div><span class="fl-kicker">'.finance_lab_e($typeLabel).'</span><strong>'.finance_lab_e($method['label'] ?? 'Forma de pagamento').'</strong><small>'.((int)($method['active'] ?? 0)===1?'Ativa':'Inativa').'</small></div><a class="fl-edit-link" href="/admin/billing-lab.php?edit_method='.(int)$method['id'].'">Editar</a></article>';
    }
    echo '</div></section>';
}

function finance_lab_confirm_proof($input)
{
    if (!finance_lab_table_exists('billing_proofs') || !finance_lab_table_exists('billing_payments')) {
        throw new RuntimeException('A confirmacao de pagamento ainda nao esta disponivel.');
    }

    $proofId = (int)($input['proof_id'] ?? 0);
    $clientId = (int)($input['client_id'] ?? 0);
    if ($proofId <= 0 || $clientId <= 0) throw new RuntimeException('Comprovante invalido.');

    $q = finance_lab_query_all(
        "SELECT pr.*,c.amount charge_amount,c.status charge_status,c.contract_id,c.competency_id,c.category,c.installment_count,
                cp.competence_date,pm.label payment_method_label,pm.method_type
         FROM billing_proofs pr
         JOIN billing_charges c ON c.id=pr.charge_id
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         LEFT JOIN billing_payment_methods pm ON pm.id=pr.payment_method_id
         WHERE pr.id=? AND pr.client_id=? LIMIT 1",
        array($proofId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) throw new RuntimeException('Comprovante nao encontrado.');
    $proof = $q['rows'][0];
    if ((string)$proof['status'] !== 'pending') throw new RuntimeException('Este comprovante ja foi analisado.');
    if ((string)$proof['charge_status'] === 'cancelled') throw new RuntimeException('A parcela vinculada esta cancelada.');

    $amount = finance_lab_parse_money($input['amount_received'] ?? '');
    if ($amount <= 0) throw new RuntimeException('Informe o valor recebido.');

    $paidOn = trim((string)($input['paid_on'] ?? date('Y-m-d')));
    if (!finance_lab_valid_date($paidOn)) throw new RuntimeException('Informe uma data de pagamento valida.');
    finance_payment_validate_recurring_date($proof,$paidOn);
    $paidAt = $paidOn . ' 12:00:00';
    $notes = trim((string)($input['notes'] ?? ''));

    $chargeAmount = round((float)$proof['charge_amount'],2);

    $method = trim((string)($proof['payment_method_label'] ?? ''));
    if ($method === '') $method = trim((string)($proof['method_type'] ?? ''));
    if ($method === '') $method = 'Comprovante';

    $db = adm_db();
    $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT status FROM billing_proofs WHERE id=? FOR UPDATE");
        $lock->execute(array($proofId));
        $lockedStatus = (string)$lock->fetchColumn();
        if ($lockedStatus !== 'pending') {
            throw new RuntimeException('Este comprovante ja foi analisado.');
        }

        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $chargeLock = $db->prepare(
            "SELECT c.amount,".$paidExpr." effective_paid
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             WHERE c.id=? FOR UPDATE"
        );
        $chargeLock->execute(array((int)$proof['charge_id']));
        $lockedCharge = $chargeLock->fetch();
        if (!$lockedCharge) throw new RuntimeException('Parcela nao encontrada.');
        $chargeAmount = round((float)$lockedCharge['amount'],2);
        $alreadyPaid = round((float)($lockedCharge['effective_paid']??0),2);
        $remaining = round($chargeAmount - $alreadyPaid,2);
        if ($remaining <= 0) throw new RuntimeException('Esta parcela ja esta quitada.');
        if ($amount > $remaining + 0.001) {
            throw new RuntimeException('O valor recebido excede o saldo de '.finance_lab_money($remaining).'.');
        }

        $st = $db->prepare(
            "INSERT INTO billing_payments
            (charge_id,client_id,proof_id,payment_method_id,amount,method,reference,notes,paid_at,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,NOW())"
        );
        $st->execute(array(
            (int)$proof['charge_id'],
            $clientId,
            $proofId,
            !empty($proof['payment_method_id']) ? (int)$proof['payment_method_id'] : null,
            $amount,
            $method,
            'Comprovante #' . $proofId,
            $notes,
            $paidAt
        ));
        $paymentId = (int)$db->lastInsertId();

        $reviewer = (int)(adm_user()['id'] ?? 0);
        $db->prepare(
            "UPDATE billing_proofs
             SET status='approved',review_notes=?,reviewed_at=NOW(),reviewed_by=?
             WHERE id=? AND status='pending'"
        )->execute(array($notes,$reviewer ?: null,$proofId));

        $newPaid = round($alreadyPaid + $amount,2);
        if ($newPaid + 0.001 >= $chargeAmount) {
            $db->prepare("UPDATE billing_charges SET status='paid',paid_at=?,updated_at=NOW() WHERE id=?")
                ->execute(array($paidAt,(int)$proof['charge_id']));
        } else {
            $db->prepare("UPDATE billing_charges SET status='partial',paid_at=NULL,updated_at=NOW() WHERE id=?")
                ->execute(array((int)$proof['charge_id']));
        }

        $competencyId = (int)$proof['competency_id'];
        $totalQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status<>'cancelled'");
        $totalQ->execute(array($competencyId));
        $totalCharges = (int)$totalQ->fetchColumn();

        $paidCountQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status='paid'");
        $paidCountQ->execute(array($competencyId));
        $paidCharges = (int)$paidCountQ->fetchColumn();
        $partialCountQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status='partial'");
        $partialCountQ->execute(array($competencyId));
        $partialCharges = (int)$partialCountQ->fetchColumn();

        $competencyStatus = ($totalCharges > 0 && $paidCharges === $totalCharges)
            ? 'paid'
            : (($paidCharges > 0 || $partialCharges > 0) ? 'partial' : 'open');
        $db->prepare("UPDATE billing_competencies SET status=?,updated_at=NOW() WHERE id=?")
            ->execute(array($competencyStatus,$competencyId));

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_payment_confirmed','billing_payment',(string)$paymentId,array(
        'proof_id'=>$proofId,
        'client_id'=>$clientId,
        'charge_id'=>(int)$proof['charge_id'],
        'amount'=>$amount,
        'paid_on'=>$paidOn,
        'source'=>'finance_lab_v4.25.10'
    ));
    adm_log('FINANCE_LAB_PAYMENT_CONFIRMED',array(
        'payment_id'=>$paymentId,
        'proof_id'=>$proofId,
        'charge_id'=>(int)$proof['charge_id'],
        'amount'=>$amount
    ));

    return $paymentId;
}

function finance_lab_store_manual_payment_proof($file)
{
    if (!is_array($file) || !isset($file['error'])) return null;

    $error = (int)$file['error'];
    if ($error === UPLOAD_ERR_NO_FILE) return null;
    if ($error !== UPLOAD_ERR_OK) {
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('O comprovante excede o limite permitido.');
        }
        throw new RuntimeException('Nao foi possivel receber o comprovante.');
    }

    if (!finance_lab_table_exists('billing_proofs')) {
        throw new RuntimeException('O anexo de comprovante ainda nao esta disponivel.');
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 8 * 1024 * 1024) {
        throw new RuntimeException('O comprovante deve ter no maximo 8 MB.');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Upload de comprovante invalido.');
    }

    if (!class_exists('finfo')) {
        throw new RuntimeException('A validacao segura do arquivo nao esta disponivel no servidor.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $allowed = array(
        'application/pdf'=>'pdf',
        'image/jpeg'=>'jpg',
        'image/png'=>'png'
    );
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Envie o comprovante em PDF, JPG ou PNG.');
    }

    $dirRelative = 'storage/billing/proofs/' . date('Y') . '/' . date('m');
    $dir = COTATIVA_ROOT . '/' . $dirRelative;
    if (!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)) {
        throw new RuntimeException('Nao foi possivel preparar o armazenamento do comprovante.');
    }

    $filename = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
    $relativePath = $dirRelative . '/' . $filename;
    $destination = COTATIVA_ROOT . '/' . $relativePath;
    if (!move_uploaded_file($tmp,$destination)) {
        throw new RuntimeException('Nao foi possivel armazenar o comprovante.');
    }
    @chmod($destination,0640);

    $original = trim((string)($file['name'] ?? 'comprovante'));
    if ($original === '') $original = 'comprovante.' . $allowed[$mime];
    if (function_exists('mb_substr')) $original = mb_substr($original,0,255,'UTF-8');
    else $original = substr($original,0,255);

    return array(
        'original_name'=>$original,
        'storage_path'=>$relativePath,
        'absolute_path'=>$destination,
        'mime_type'=>$mime,
        'file_size'=>$size
    );
}

function finance_lab_register_manual_payment($input,$file=null)
{
    if (!finance_lab_table_exists('billing_charges') || !finance_lab_table_exists('billing_payments')) {
        throw new RuntimeException('O registro manual de pagamento ainda nao esta disponivel.');
    }

    $clientId = (int)($input['client_id'] ?? 0);
    $chargeId = (int)($input['charge_id'] ?? 0);
    if ($clientId <= 0 || $chargeId <= 0) {
        throw new RuntimeException('Parcela invalida.');
    }

    $q = finance_lab_query_all(
        "SELECT c.*,cp.competence_date
         FROM billing_charges c
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         WHERE c.id=? AND c.client_id=? LIMIT 1",
        array($chargeId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) {
        throw new RuntimeException('Parcela nao encontrada para este cliente.');
    }
    $charge = $q['rows'][0];
    if ((string)($charge['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Esta parcela esta cancelada.');
    }

    $method = finance_lab_payment_method_by_id((int)($input['payment_method_id'] ?? 0));
    if (!$method) {
        throw new RuntimeException('Selecione uma forma de pagamento ativa.');
    }

    $amount = finance_lab_parse_money($input['amount_received'] ?? '');
    if ($amount <= 0) {
        throw new RuntimeException('Informe o valor recebido.');
    }

    $paidOn = trim((string)($input['paid_on'] ?? date('Y-m-d')));
    if (!finance_lab_valid_date($paidOn)) {
        throw new RuntimeException('Informe uma data de pagamento valida.');
    }
    if ($paidOn > date('Y-m-d')) {
        throw new RuntimeException('A data do pagamento nao pode estar no futuro.');
    }
    finance_payment_validate_recurring_date($charge,$paidOn);

    $notes = trim((string)($input['notes'] ?? ''));
    $paidAt = $paidOn . ' 12:00:00';
    $methodLabel = trim((string)($method['label'] ?? 'Pagamento manual'));
    if ($methodLabel === '') $methodLabel = 'Pagamento manual';

    $db = adm_db();
    $storedProof = null;
    $proofId = null;
    try {
        $storedProof = finance_lab_store_manual_payment_proof($file);
        $db->beginTransaction();

        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $lock = $db->prepare(
            "SELECT c.amount,c.status,c.competency_id,c.one_off_id,".$paidExpr." effective_paid
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             WHERE c.id=? AND c.client_id=?
             FOR UPDATE"
        );
        $lock->execute(array($chargeId,$clientId));
        $locked = $lock->fetch();
        if (!$locked) throw new RuntimeException('Parcela nao encontrada.');
        if ((string)$locked['status'] === 'cancelled') throw new RuntimeException('Esta parcela esta cancelada.');

        $alreadyPaid = round((float)($locked['effective_paid']??0),2);

        $total = round((float)$locked['amount'],2);
        $remaining = round($total-$alreadyPaid,2);
        if ($remaining <= 0) {
            throw new RuntimeException('Esta parcela ja esta quitada.');
        }
        if ($amount > $remaining + 0.001) {
            throw new RuntimeException('O valor recebido excede o saldo de '.finance_lab_money($remaining).'.');
        }

        if ($storedProof) {
            $reviewer = (int)(adm_user()['id'] ?? 0);
            $proofSt = $db->prepare(
                "INSERT INTO billing_proofs
                (share_link_id,client_id,competency_id,charge_id,payment_method_id,declared_amount,original_name,storage_path,mime_type,file_size,status,review_notes,uploaded_at,reviewed_at,reviewed_by)
                VALUES (NULL,?,?,?,?,?,?,?,?,?,'approved',?,NOW(),NOW(),?)"
            );
            $proofSt->execute(array(
                $clientId,
                !empty($locked['competency_id']) ? (int)$locked['competency_id'] : null,
                $chargeId,
                (int)$method['id'],
                $amount,
                (string)$storedProof['original_name'],
                (string)$storedProof['storage_path'],
                (string)$storedProof['mime_type'],
                (int)$storedProof['file_size'],
                $notes !== '' ? $notes : 'Anexado no registro manual',
                $reviewer ?: null
            ));
            $proofId = (int)$db->lastInsertId();
        }

        $st = $db->prepare(
            "INSERT INTO billing_payments
            (charge_id,client_id,proof_id,payment_method_id,amount,method,reference,notes,paid_at,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,NOW())"
        );
        $st->execute(array(
            $chargeId,
            $clientId,
            $proofId ?: null,
            (int)$method['id'],
            $amount,
            $methodLabel,
            $proofId ? 'Pagamento manual · comprovante #' . $proofId : 'Pagamento manual',
            $notes !== '' ? $notes : null,
            $paidAt
        ));
        $paymentId = (int)$db->lastInsertId();

        $newPaid = round($alreadyPaid+$amount,2);
        $newStatus = ($newPaid + 0.001 >= $total) ? 'paid' : 'partial';
        $db->prepare(
            "UPDATE billing_charges
             SET status=?,paid_at=?,updated_at=NOW()
             WHERE id=?"
        )->execute(array(
            $newStatus,
            $newStatus === 'paid' ? $paidAt : null,
            $chargeId
        ));

        $competencyId = (int)($locked['competency_id'] ?? 0);
        if ($competencyId > 0 && finance_lab_table_exists('billing_competencies')) {
            $totalQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status<>'cancelled'");
            $totalQ->execute(array($competencyId));
            $totalCharges = (int)$totalQ->fetchColumn();

            $paidCountQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status='paid'");
            $paidCountQ->execute(array($competencyId));
            $paidCharges = (int)$paidCountQ->fetchColumn();

            $anyPayQ = $db->prepare(
                "SELECT COUNT(*)
                 FROM billing_payments p
                 JOIN billing_charges c ON c.id=p.charge_id
                 WHERE c.competency_id=?"
            );
            $anyPayQ->execute(array($competencyId));
            $anyPayments = (int)$anyPayQ->fetchColumn();

            $competencyStatus = ($totalCharges > 0 && $paidCharges === $totalCharges)
                ? 'paid'
                : ($anyPayments > 0 ? 'partial' : 'open');

            $db->prepare("UPDATE billing_competencies SET status=?,updated_at=NOW() WHERE id=?")
                ->execute(array($competencyStatus,$competencyId));
        }

        $oneOffId = (int)($locked['one_off_id'] ?? 0);
        if ($oneOffId > 0 && finance_lab_table_exists('billing_one_offs')) {
            $db->prepare("UPDATE billing_one_offs SET status=?,updated_at=NOW() WHERE id=?")
                ->execute(array($newStatus,$oneOffId));
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($storedProof && !empty($storedProof['absolute_path'])) {
            @unlink((string)$storedProof['absolute_path']);
        }
        throw $e;
    }

    adm_audit('finance_lab_manual_payment_created','billing_payment',(string)$paymentId,array(
        'client_id'=>$clientId,
        'charge_id'=>$chargeId,
        'amount'=>$amount,
        'paid_on'=>$paidOn,
        'payment_method_id'=>(int)$method['id'],
        'proof_id'=>$proofId ?: null,
        'source'=>'finance_lab_v4.26.47'
    ));
    adm_log('FINANCE_LAB_MANUAL_PAYMENT_CREATED',array(
        'payment_id'=>$paymentId,
        'client_id'=>$clientId,
        'charge_id'=>$chargeId,
        'amount'=>$amount,
        'paid_on'=>$paidOn,
        'proof_id'=>$proofId ?: null
    ));

    return $paymentId;
}

function finance_lab_update_movement($input)
{
    if (!finance_lab_table_exists('billing_payments') || !finance_lab_table_exists('billing_charges')) {
        throw new RuntimeException('Movimentos financeiros ainda nao estao disponiveis.');
    }

    $paymentId = (int)($input['payment_id'] ?? 0);
    $clientId = (int)($input['client_id'] ?? 0);
    if ($paymentId <= 0 || $clientId <= 0) {
        throw new RuntimeException('Movimento invalido.');
    }

    $q = finance_lab_query_all(
        "SELECT p.*,c.id charge_id,c.amount charge_amount,c.status charge_status,
                c.contract_id,c.competency_id,c.one_off_id,c.category,c.installment_count,
                cp.competence_date,o.competence_date one_off_competence
         FROM billing_payments p
         JOIN billing_charges c ON c.id=p.charge_id
         LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
         LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
         WHERE p.id=? AND p.client_id=? LIMIT 1",
        array($paymentId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) throw new RuntimeException('Movimento nao encontrado.');
    $current = $q['rows'][0];
    if ((string)($current['charge_status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Nao e possivel editar um recebimento de cobranca cancelada.');
    }

    $paidOn = trim((string)($input['paid_on'] ?? ''));
    if ($paidOn === '' || !finance_lab_valid_date($paidOn)) {
        throw new RuntimeException('Informe uma data de recebimento valida.');
    }
    if ($paidOn > date('Y-m-d')) {
        throw new RuntimeException('A data do recebimento nao pode estar no futuro.');
    }
    finance_payment_validate_recurring_date($current,$paidOn);

    $oneOffId = (int)($current['one_off_id'] ?? 0);
    $competenceDate = null;
    if ($oneOffId > 0) {
        $competenceDate = finance_lab_competence_date($input['competence_month'] ?? '');
    }

    $chargeId = (int)$current['charge_id'];
    $paidAt = $paidOn . ' 12:00:00';
    $db = adm_db();
    $db->beginTransaction();
    try {
        $db->prepare(
            "UPDATE billing_payments SET paid_at=? WHERE id=? AND client_id=?"
        )->execute(array($paidAt,$paymentId,$clientId));

        if ($oneOffId > 0 && $competenceDate !== null) {
            $db->prepare(
                "UPDATE billing_one_offs SET competence_date=?,updated_at=NOW() WHERE id=? AND client_id=?"
            )->execute(array($competenceDate,$oneOffId,$clientId));
        }

        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $lastExpr=finance_payment_effective_last_paid_sql('c','cp');
        $paidQ = $db->prepare(
            "SELECT ".$paidExpr." total_paid,".$lastExpr." last_paid_at
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             WHERE c.id=?"
        );
        $paidQ->execute(array($chargeId));
        $paidState = $paidQ->fetch() ?: array('total_paid'=>0,'last_paid_at'=>null);

        $total = round((float)($current['charge_amount'] ?? 0),2);
        $totalPaid = round((float)($paidState['total_paid'] ?? 0),2);
        if ($totalPaid <= 0.001) {
            $chargeStatus = 'open';
            $chargePaidAt = null;
        } elseif ($totalPaid + 0.001 >= $total) {
            $chargeStatus = 'paid';
            $chargePaidAt = (string)($paidState['last_paid_at'] ?? '');
            if ($chargePaidAt === '') $chargePaidAt = null;
        } else {
            $chargeStatus = 'partial';
            $chargePaidAt = null;
        }

        $db->prepare(
            "UPDATE billing_charges SET status=?,paid_at=?,updated_at=NOW() WHERE id=? AND client_id=?"
        )->execute(array($chargeStatus,$chargePaidAt,$chargeId,$clientId));

        if ($oneOffId > 0 && finance_lab_table_exists('billing_one_offs')) {
            $db->prepare("UPDATE billing_one_offs SET status=?,updated_at=NOW() WHERE id=?")
                ->execute(array($chargeStatus,$oneOffId));
        }

        $competencyId = (int)($current['competency_id'] ?? 0);
        if ($competencyId > 0 && finance_lab_table_exists('billing_competencies')) {
            $totalQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status<>'cancelled'");
            $totalQ->execute(array($competencyId));
            $totalCharges = (int)$totalQ->fetchColumn();

            $paidCountQ = $db->prepare("SELECT COUNT(*) FROM billing_charges WHERE competency_id=? AND status='paid'");
            $paidCountQ->execute(array($competencyId));
            $paidCharges = (int)$paidCountQ->fetchColumn();

            $anyPayQ = $db->prepare(
                "SELECT COUNT(*) FROM billing_payments p
                 JOIN billing_charges c ON c.id=p.charge_id
                 WHERE c.competency_id=?"
            );
            $anyPayQ->execute(array($competencyId));
            $anyPayments = (int)$anyPayQ->fetchColumn();

            $competencyStatus = ($totalCharges > 0 && $paidCharges === $totalCharges)
                ? 'paid'
                : ($anyPayments > 0 ? 'partial' : 'open');
            $db->prepare("UPDATE billing_competencies SET status=?,updated_at=NOW() WHERE id=?")
                ->execute(array($competencyStatus,$competencyId));
        }

        if (finance_lab_table_exists('billing_documents')) {
            $db->prepare(
                "UPDATE billing_documents
                 SET status='superseded'
                 WHERE status='active'
                   AND (
                        (payment_id=? AND document_type='receipt')
                        OR
                        (charge_id=? AND document_type='billing_statement')
                   )"
            )->execute(array($paymentId,$chargeId));
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    adm_audit('finance_lab_movement_updated','billing_payment',(string)$paymentId,array(
        'client_id'=>$clientId,
        'charge_id'=>$chargeId,
        'one_off_id'=>$oneOffId ?: null,
        'old_paid_at'=>(string)($current['paid_at'] ?? ''),
        'paid_on'=>$paidOn,
        'competence'=>$competenceDate !== null ? substr($competenceDate,0,7) : null,
        'source'=>'finance_lab_v4.25.20'
    ));
    adm_log('FINANCE_LAB_MOVEMENT_UPDATED',array(
        'payment_id'=>$paymentId,
        'client_id'=>$clientId,
        'charge_id'=>$chargeId,
        'paid_on'=>$paidOn,
        'competence'=>$competenceDate !== null ? substr($competenceDate,0,7) : null
    ));

    return array(
        'payment_id'=>$paymentId,
        'year'=>(int)date('Y',strtotime($paidAt)),
        'month'=>(int)date('n',strtotime($paidAt))
    );
}

function finance_lab_reject_proof($input)
{
    if (!finance_lab_table_exists('billing_proofs')) throw new RuntimeException('Comprovantes indisponiveis.');

    $proofId = (int)($input['proof_id'] ?? 0);
    $clientId = (int)($input['client_id'] ?? 0);
    $notes = trim((string)($input['notes'] ?? ''));

    $q = finance_lab_query_all(
        "SELECT id,status FROM billing_proofs WHERE id=? AND client_id=? LIMIT 1",
        array($proofId,$clientId)
    );
    if (!$q['ok'] || !$q['rows']) throw new RuntimeException('Comprovante nao encontrado.');
    if ((string)$q['rows'][0]['status'] !== 'pending') throw new RuntimeException('Este comprovante ja foi analisado.');

    $reviewer = (int)(adm_user()['id'] ?? 0);
    $st = adm_db()->prepare(
        "UPDATE billing_proofs
         SET status='rejected',review_notes=?,reviewed_at=NOW(),reviewed_by=?
         WHERE id=? AND client_id=? AND status='pending'"
    );
    $st->execute(array($notes,$reviewer ?: null,$proofId,$clientId));

    adm_audit('finance_lab_proof_rejected','billing_proof',(string)$proofId,array(
        'client_id'=>$clientId,
        'notes'=>$notes,
        'source'=>'finance_lab_v4.25.10'
    ));
    adm_log('FINANCE_LAB_PROOF_REJECTED',array('proof_id'=>$proofId,'client_id'=>$clientId));
}

function finance_lab_period_from_request()
{
    $year = (int)($_GET['year'] ?? date('Y'));
    $month = (int)($_GET['month'] ?? date('n'));

    if ($year < 2000 || $year > 2100) $year = (int)date('Y');
    if ($month < 1 || $month > 12) $month = (int)date('n');

    $start = sprintf('%04d-%02d-01',$year,$month);
    $next = date('Y-m-d',strtotime($start . ' +1 month'));

    return array(
        'year'=>$year,
        'month'=>$month,
        'start'=>$start,
        'next'=>$next,
        'label'=>date('m/Y',strtotime($start))
    );
}

function finance_lab_available_years($tables)
{
    $years = array((int)date('Y'));

    $queries = array();
    if (!empty($tables['billing_payments'])) {
        $queries[] = "SELECT DISTINCT YEAR(paid_at) y FROM billing_payments WHERE paid_at IS NOT NULL";
    }
    if (!empty($tables['billing_competencies'])) {
        $queries[] = "SELECT DISTINCT YEAR(competence_date) y FROM billing_competencies WHERE competence_date IS NOT NULL";
    }
    if (!empty($tables['billing_one_offs'])) {
        $queries[] = "SELECT DISTINCT YEAR(competence_date) y FROM billing_one_offs WHERE competence_date IS NOT NULL";
    }

    foreach ($queries as $sql) {
        $q = finance_lab_query_all($sql,array());
        if (!$q['ok']) continue;
        foreach ($q['rows'] as $row) {
            $y = (int)($row['y'] ?? 0);
            if ($y >= 2000 && $y <= 2100) $years[] = $y;
        }
    }

    $selectedYear = (int)($_GET['year'] ?? 0);
    if ($selectedYear >= 2000 && $selectedYear <= 2100) $years[] = $selectedYear;

    $years = array_values(array_unique($years));
    rsort($years,SORT_NUMERIC);
    return $years;
}

function finance_lab_period_snapshot($tables, $period)
{
    $start = (string)$period['start'];
    $next = (string)$period['next'];
    $year = (int)$period['year'];

    $data = array(
        'recurring_billed'=>0.0,
        'extras_billed'=>0.0,
        'bonus_billed'=>0.0,
        'other_one_off_billed'=>0.0,
        'total_billed'=>0.0,
        'received'=>0.0,
        'received_recurring'=>0.0,
        'received_extras'=>0.0,
        'received_bonus'=>0.0,
        'period_balance'=>0.0,
        'period_overdue'=>0.0,
        'movements'=>array(),
        'year_months'=>array_fill(1,12,0.0),
        'year_billed_months'=>array_fill(1,12,0.0),
        'years'=>finance_lab_available_years($tables),
        'errors'=>array()
    );

    if (!empty($tables['billing_competencies'])) {
        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(expected_amount),0)
             FROM billing_competencies
             WHERE competence_date>=? AND competence_date<? AND status<>'cancelled'",
            array($start,$next)
        );
        if ($q['ok']) $data['recurring_billed'] = (float)$q['value'];
        else $data['errors'][] = 'Faturado recorrente: '.$q['error'];

        $q = finance_lab_query_all(
            "SELECT MONTH(competence_date) month_no,COALESCE(SUM(expected_amount),0) total
             FROM billing_competencies
             WHERE competence_date>=? AND competence_date<? AND status<>'cancelled'
             GROUP BY MONTH(competence_date)",
            array(sprintf('%04d-01-01',$year),sprintf('%04d-01-01',$year+1))
        );
        if ($q['ok']) {
            foreach ($q['rows'] as $row) {
                $m=(int)($row['month_no'] ?? 0);
                if ($m>=1 && $m<=12) $data['year_billed_months'][$m]+=(float)$row['total'];
            }
        } else {
            $data['errors'][]='Faturado anual recorrente: '.$q['error'];
        }
    }

    if (!empty($tables['billing_one_offs'])) {
        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(CASE WHEN entry_type='bonus' THEN 0 ELSE amount END),0)
             FROM billing_one_offs
             WHERE competence_date>=? AND competence_date<? AND status<>'cancelled'",
            array($start,$next)
        );
        if ($q['ok']) $data['extras_billed'] = (float)$q['value'];
        else $data['errors'][] = 'Extras do periodo: '.$q['error'];

        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(CASE WHEN entry_type='bonus' THEN amount ELSE 0 END),0)
             FROM billing_one_offs
             WHERE competence_date>=? AND competence_date<? AND status<>'cancelled'",
            array($start,$next)
        );
        if ($q['ok']) $data['bonus_billed'] = (float)$q['value'];
        else $data['errors'][] = 'Bonus do periodo: '.$q['error'];

        $q = finance_lab_query_all(
            "SELECT MONTH(competence_date) month_no,COALESCE(SUM(amount),0) total
             FROM billing_one_offs
             WHERE competence_date>=? AND competence_date<? AND status<>'cancelled'
             GROUP BY MONTH(competence_date)",
            array(sprintf('%04d-01-01',$year),sprintf('%04d-01-01',$year+1))
        );
        if ($q['ok']) {
            foreach ($q['rows'] as $row) {
                $m=(int)($row['month_no'] ?? 0);
                if ($m>=1 && $m<=12) $data['year_billed_months'][$m]+=(float)$row['total'];
            }
        } else {
            $data['errors'][]='Faturado anual avulso: '.$q['error'];
        }
    }

    $data['total_billed'] = $data['recurring_billed'] + $data['extras_billed'] + $data['bonus_billed'];

    if (!empty($tables['billing_payments'])) {
        $q = finance_lab_query_all(
            "SELECT p.id,p.client_id,p.amount,p.method,p.reference,p.notes,p.paid_at,
                    c.id charge_id,c.description,c.category,c.competency_id,c.one_off_id,
                    cl.name client_name,cl.company_name,
                    o.entry_type,o.title one_off_title,o.competence_date one_off_competence
             FROM billing_payments p
             JOIN billing_charges c ON c.id=p.charge_id
             JOIN billing_clients cl ON cl.id=p.client_id
             LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
             WHERE p.paid_at>=? AND p.paid_at<?
             ORDER BY p.paid_at DESC,p.id DESC",
            array($start,$next)
        );
        if ($q['ok']) {
            $data['movements'] = $q['rows'];
            foreach ($q['rows'] as $row) {
                $amount = (float)($row['amount'] ?? 0);
                $data['received'] += $amount;
                if (!empty($row['one_off_id'])) {
                    if ((string)($row['entry_type'] ?? '') === 'bonus') $data['received_bonus'] += $amount;
                    else $data['received_extras'] += $amount;
                } else {
                    $data['received_recurring'] += $amount;
                }
            }
        } else {
            $data['errors'][] = 'Movimentos recebidos: '.$q['error'];
        }

        $q = finance_lab_query_all(
            "SELECT MONTH(paid_at) month_no,COALESCE(SUM(amount),0) total
             FROM billing_payments
             WHERE paid_at>=? AND paid_at<?
             GROUP BY MONTH(paid_at)",
            array(sprintf('%04d-01-01',$year),sprintf('%04d-01-01',$year+1))
        );
        if ($q['ok']) {
            foreach ($q['rows'] as $row) {
                $m = (int)($row['month_no'] ?? 0);
                if ($m>=1 && $m<=12) $data['year_months'][$m] = (float)$row['total'];
            }
        } else {
            $data['errors'][] = 'Historico anual: '.$q['error'];
        }
    }

    if (!empty($tables['billing_charges'])) {
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0)
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
             WHERE c.status<>'cancelled'
               AND (
                    (c.competency_id IS NOT NULL AND cp.competence_date>=? AND cp.competence_date<?)
                    OR
                    (c.one_off_id IS NOT NULL AND o.competence_date>=? AND o.competence_date<?)
               )",
            array($start,$next,$start,$next)
        );
        if ($q['ok']) $data['period_balance'] = (float)$q['value'];
        else $data['errors'][] = 'Saldo do periodo: '.$q['error'];

        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0)
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
             WHERE c.status<>'cancelled'
               AND c.due_date<CURDATE()
               AND (
                    (c.competency_id IS NOT NULL AND cp.competence_date>=? AND cp.competence_date<?)
                    OR
                    (c.one_off_id IS NOT NULL AND o.competence_date>=? AND o.competence_date<?)
               )",
            array($start,$next,$start,$next)
        );
        if ($q['ok']) $data['period_overdue'] = (float)$q['value'];
        else $data['errors'][] = 'Atrasado do periodo: '.$q['error'];
    }

    return $data;
}

function finance_lab_month_names()
{
    return array(
        1=>'Jan',2=>'Fev',3=>'Mar',4=>'Abr',5=>'Mai',6=>'Jun',
        7=>'Jul',8=>'Ago',9=>'Set',10=>'Out',11=>'Nov',12=>'Dez'
    );
}

function finance_lab_month_full_names()
{
    return array(
        1=>'Janeiro',2=>'Fevereiro',3=>'Marco',4=>'Abril',5=>'Maio',6=>'Junho',
        7=>'Julho',8=>'Agosto',9=>'Setembro',10=>'Outubro',11=>'Novembro',12=>'Dezembro'
    );
}

function finance_lab_render_period_calendar($period, $data)
{
    $months = finance_lab_month_names();
    $year = (int)$period['year'];
    $month = (int)$period['month'];

    echo '<section class="fl-card fl-calendar" id="finance-calendar" data-finance-calendar>';
    echo '<div class="fl-calendar-head"><div><span class="fl-kicker">CALENDARIO FINANCEIRO</span><h2>Historico mensal</h2><p>Competencia mostra o que foi faturado; data do pagamento mostra o que realmente entrou.</p></div>';
    echo '<form method="get" class="fl-year-picker" data-finance-year-form><input type="hidden" name="month" value="'.$month.'"><label><span>Ano</span><select name="year" data-finance-year-select>';
    foreach ($data['years'] as $availableYear) {
        $y=(int)$availableYear;
        echo '<option value="'.$y.'"'.($y===$year?' selected':'').'>'.$y.'</option>';
    }
    echo '</select></label></form></div>';

    echo '<div class="fl-month-picker">';
    foreach ($months as $number=>$label) {
        $url='/admin/billing-lab.php?year='.$year.'&month='.$number;
        echo '<a href="'.finance_lab_e($url).'" data-finance-period-link class="'.($number===$month?'active':'').'"><span>'.finance_lab_e($label).'</span><small>'.finance_lab_money($data['year_months'][$number] ?? 0).'</small></a>';
    }
    echo '</div>';
    echo '</section>';
}

function finance_lab_render_period_metrics($period, $data)
{
    $fullMonths = finance_lab_month_full_names();
    $periodLabel = ($fullMonths[(int)$period['month']] ?? date('m',strtotime((string)$period['start']))) . ' de ' . (int)$period['year'];
    $totalBilled = max(0.0,(float)($data['total_billed'] ?? 0));
    $periodBalance = max(0.0,(float)($data['period_balance'] ?? 0));
    $settled = max(0.0,min($totalBilled,$totalBilled-$periodBalance));
    $settledPercent = $totalBilled>0.001 ? max(0.0,min(100.0,($settled/$totalBilled)*100)) : 0.0;
    $extraAndBonus = (float)($data['extras_billed'] ?? 0) + (float)($data['bonus_billed'] ?? 0);

    echo '<section class="fl-period-title fl-period-title-v2"><div><span class="fl-kicker">MÊS SELECIONADO</span><h2>'.finance_lab_e($periodLabel).'</h2><p>Competência mostra o que pertence ao mês; caixa mostra o que realmente entrou pela data do pagamento.</p></div><span>Visão mensal</span></section>';

    echo '<div class="fl-metrics fl-period-primary">';
    echo '<article class="fl-metric-accent billed"><span>Faturado no mês</span><strong>'.finance_lab_money($totalBilled).'</strong><small>Pela competência</small></article>';
    echo '<article class="fl-metric-accent received"><span>Recebido no mês</span><strong>'.finance_lab_money($data['received'] ?? 0).'</strong><small>Pela data real do pagamento</small></article>';
    echo '<article class="fl-metric-accent open"><span>A receber desta competência</span><strong>'.finance_lab_money($periodBalance).'</strong><small>Saldo atual das cobranças do mês</small></article>';
    echo '<article class="fl-metric-accent settled"><span>Quitado da competência</span><strong>'.number_format($settledPercent,1,',','.').'%</strong><small>'.finance_lab_money($settled).' já liquidado</small></article>';
    echo '</div>';

    echo '<div class="fl-period-breakdown-label"><span>COMPOSIÇÃO DO MÊS</span><small>Detalhamento sem misturar com a carteira acumulada</small></div>';
    echo '<div class="fl-metrics fl-period-breakdown">';
    echo '<article><span>Recorrente</span><strong>'.finance_lab_money($data['recurring_billed'] ?? 0).'</strong><small>Contratos desta competência</small></article>';
    echo '<article><span>Extras / avulsos</span><strong>'.finance_lab_money($data['extras_billed'] ?? 0).'</strong><small>Serviços fora da mensalidade</small></article>';
    echo '<article><span>Bônus</span><strong>'.finance_lab_money($data['bonus_billed'] ?? 0).'</strong><small>Ganhos adicionais registrados</small></article>';
    echo '<article class="'.(((float)($data['period_overdue'] ?? 0))>0.001?'is-danger':'').'"><span>Em atraso desta competência</span><strong>'.finance_lab_money($data['period_overdue'] ?? 0).'</strong><small>'.($extraAndBonus>0.001?'Extras + bônus: '.finance_lab_money($extraAndBonus):'Somente saldo vencido deste mês').'</small></article>';
    echo '</div>';
}

function finance_lab_render_portfolio_metrics($snapshot)
{
    $metrics = is_array($snapshot['metrics'] ?? null) ? $snapshot['metrics'] : array();
    $nextDue = trim((string)($metrics['next_due_date'] ?? ''));
    $nextDueLabel = $nextDue!=='' ? date('d/m/Y',strtotime($nextDue)) : '—';
    $nextDueSmall = $nextDue!==''
        ? finance_lab_money($metrics['next_due_amount'] ?? 0).' · '.(int)($metrics['next_due_clients'] ?? 0).' cliente(s)'
        : 'Nenhum vencimento futuro em aberto';

    echo '<section class="fl-card fl-portfolio-summary">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">CARTEIRA / ACUMULADO</span><h2>Posição financeira atual</h2><p>Estes números independem do mês selecionado acima e mostram a situação total da carteira hoje.</p></div><span class="fl-portfolio-badge">VISÃO ATUAL</span></div>';
    echo '<div class="fl-portfolio-metrics">';
    echo '<article><span>Recorrência mensal contratada</span><strong>'.finance_lab_money($metrics['recurring'] ?? 0).'</strong><small>Contratos ativos</small></article>';
    echo '<article class="'.(((float)($metrics['open'] ?? 0))>0.001?'has-open':'').'"><span>Total em aberto</span><strong>'.finance_lab_money($metrics['open'] ?? 0).'</strong><small>Todas as competências e extras</small></article>';
    echo '<article class="'.(((float)($metrics['overdue'] ?? 0))>0.001?'has-overdue':'').'"><span>Total em atraso</span><strong>'.finance_lab_money($metrics['overdue'] ?? 0).'</strong><small>Saldo vencido da carteira</small></article>';
    echo '<article><span>Clientes com saldo</span><strong>'.(int)($metrics['clients_with_open'] ?? 0).'</strong><small>Com algum valor pendente</small></article>';
    echo '<article class="'.(((int)($metrics['clients_overdue'] ?? 0))>0?'has-overdue':'').'"><span>Clientes em atraso</span><strong>'.(int)($metrics['clients_overdue'] ?? 0).'</strong><small>Com vencimento já ultrapassado</small></article>';
    echo '<article><span>Próximo vencimento</span><strong>'.finance_lab_e($nextDueLabel).'</strong><small>'.finance_lab_e($nextDueSmall).'</small></article>';
    echo '</div>';
    echo '</section>';
}

function finance_lab_render_year_overview($period, $data)
{
    $months=finance_lab_month_names();
    $billed=is_array($data['year_billed_months'] ?? null)?$data['year_billed_months']:array_fill(1,12,0.0);
    $received=is_array($data['year_months'] ?? null)?$data['year_months']:array_fill(1,12,0.0);

    $totalBilled=array_sum($billed);
    $totalReceived=array_sum($received);
    $difference=$totalBilled-$totalReceived;

    $max=0.0;
    foreach($billed as $value) $max=max($max,(float)$value);
    foreach($received as $value) $max=max($max,(float)$value);
    if($max<=0) $max=1.0;

    $left=34.0;
    $top=22.0;
    $plotW=932.0;
    $plotH=178.0;
    $bottom=$top+$plotH;
    $step=$plotW/11.0;

    $billedPoints=array();
    $receivedPoints=array();
    $pointMeta=array();

    for($m=1;$m<=12;$m++){
        $x=$left+(($m-1)*$step);
        $b=(float)($billed[$m] ?? 0);
        $r=(float)($received[$m] ?? 0);
        $yb=$bottom-(($b/$max)*$plotH);
        $yr=$bottom-(($r/$max)*$plotH);
        $billedPoints[]=number_format($x,1,'.','').','.number_format($yb,1,'.','');
        $receivedPoints[]=number_format($x,1,'.','').','.number_format($yr,1,'.','');
        $pointMeta[$m]=array('x'=>$x,'yb'=>$yb,'yr'=>$yr,'b'=>$b,'r'=>$r);
    }

    echo '<section class="fl-card fl-year-overview fl-year-chart">';
    echo '<div class="fl-year-chart-head"><div><span class="fl-kicker">VISAO ANUAL · '.(int)$period['year'].'</span><h2>Faturado x recebido</h2><p>Evolucao financeira do ano, sem repetir o seletor mensal.</p></div>';
    echo '<div class="fl-year-chart-legend"><span class="billed"><i></i>Faturado</span><span class="received"><i></i>Recebido</span></div></div>';

    echo '<div class="fl-year-summary">';
    echo '<article><span>Faturado no ano</span><strong>'.finance_lab_money($totalBilled).'</strong></article>';
    echo '<article><span>Recebido no ano</span><strong>'.finance_lab_money($totalReceived).'</strong></article>';
    echo '<article><span>Diferença</span><strong class="'.($difference>0.001?'negative':'positive').'">'.finance_lab_money(abs($difference)).'</strong><small>'.($difference>0.001?'Faturado ainda nao recebido':'Recebido acompanha o faturado').'</small></article>';
    echo '</div>';

    echo '<div class="fl-year-chart-wrap">';
    echo '<svg class="fl-year-svg" viewBox="0 0 1000 248" role="img" aria-label="Grafico anual de faturado e recebido">';
    for($g=0;$g<=4;$g++){
        $gy=$top+(($plotH/4)*$g);
        echo '<line class="grid" x1="'.$left.'" y1="'.number_format($gy,1,'.','').'" x2="'.($left+$plotW).'" y2="'.number_format($gy,1,'.','').'"></line>';
    }
    echo '<polyline class="line billed" points="'.finance_lab_e(implode(' ',$billedPoints)).'"></polyline>';
    echo '<polyline class="line received" points="'.finance_lab_e(implode(' ',$receivedPoints)).'"></polyline>';

    foreach($pointMeta as $m=>$p){
        $active=$m===(int)$period['month'];
        if($active){
            echo '<line class="selected-month" x1="'.number_format($p['x'],1,'.','').'" y1="'.$top.'" x2="'.number_format($p['x'],1,'.','').'" y2="'.$bottom.'"></line>';
        }
        echo '<circle class="point billed'.($active?' active':'').'" cx="'.number_format($p['x'],1,'.','').'" cy="'.number_format($p['yb'],1,'.','').'" r="'.($active?'5':'3.5').'"><title>'.finance_lab_e(($months[$m] ?? $m).' · Faturado '.finance_lab_money($p['b'])).'</title></circle>';
        echo '<circle class="point received'.($active?' active':'').'" cx="'.number_format($p['x'],1,'.','').'" cy="'.number_format($p['yr'],1,'.','').'" r="'.($active?'5':'3.5').'"><title>'.finance_lab_e(($months[$m] ?? $m).' · Recebido '.finance_lab_money($p['r'])).'</title></circle>';
        echo '<text class="month'.($active?' active':'').'" x="'.number_format($p['x'],1,'.','').'" y="231" text-anchor="middle">'.finance_lab_e($months[$m] ?? (string)$m).'</text>';
    }
    echo '</svg></div></section>';
}

function finance_lab_render_period_movements($data)
{
    $editId=(int)($_GET['edit_movement'] ?? 0);
    $editError=(string)($_SESSION['finance_lab_movement_error'] ?? '');
    $editOld=is_array($_SESSION['finance_lab_movement_old'] ?? null)?$_SESSION['finance_lab_movement_old']:array();
    $editSessionId=(int)($_SESSION['finance_lab_movement_id'] ?? 0);
    if($editSessionId>0) $editId=$editSessionId;
    unset($_SESSION['finance_lab_movement_error'],$_SESSION['finance_lab_movement_old'],$_SESSION['finance_lab_movement_id']);

    $year=(int)($_GET['year'] ?? date('Y'));
    $month=(int)($_GET['month'] ?? date('n'));

    echo '<section class="fl-card fl-movements" id="finance-movements">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">MOVIMENTOS RECEBIDOS</span><h2>Entradas do mes</h2><p>Somente pagamentos efetivamente registrados no periodo selecionado.</p></div><strong class="fl-count">'.count($data['movements']).'</strong></div>';

    if ((string)($_GET['movement_updated'] ?? '') === '1') {
        echo '<div class="fl-success">Movimento corrigido. O calendario, os totais mensais e a competencia foram recalculados.</div>';
    }
    if ($editError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($editError).'</p></div>';
    }

    if (!$data['movements']) {
        echo '<div class="fl-empty">Nenhum recebimento registrado neste mes.</div></section>';
        return;
    }

    echo '<div class="fl-movement-list">';
    foreach ($data['movements'] as $row) {
        $paymentId=(int)($row['id'] ?? 0);
        $client=trim((string)($row['company_name'] ?? ''));
        if ($client==='') $client=(string)($row['client_name'] ?? 'Cliente');

        $type='Mensalidade';
        if (!empty($row['one_off_id'])) {
            $type=((string)($row['entry_type'] ?? '')==='bonus') ? 'Bonus' : 'Avulso / Extra';
        }
        $desc=trim((string)($row['one_off_title'] ?? ''));
        if ($desc==='') $desc=trim((string)($row['description'] ?? $row['category'] ?? ''));

        $editUrl='/admin/billing-lab.php?year='.$year.'&month='.$month.'&edit_movement='.$paymentId.'#movement-'.$paymentId;

        echo '<article id="movement-'.$paymentId.'"><div class="fl-movement-date"><strong>'.finance_lab_e(!empty($row['paid_at'])?date('d/m',strtotime((string)$row['paid_at'])):'—').'</strong><small>'.finance_lab_e(!empty($row['paid_at'])?date('Y',strtotime((string)$row['paid_at'])):'').'</small></div>';
        echo '<div class="fl-movement-main"><strong>'.finance_lab_e($client).'</strong><span>'.finance_lab_e($type).($desc!==''?' · '.finance_lab_e($desc):'').'</span><small>'.finance_lab_e($row['method'] ?? '').'</small></div>';
        echo '<b>+'.finance_lab_money($row['amount'] ?? 0).'</b>';
        echo '<a class="fl-movement-edit-button" href="'.finance_lab_e($editUrl).'">Editar</a>';

        if ($editId === $paymentId) {
            $paidOn=(string)($editOld['paid_on'] ?? (!empty($row['paid_at'])?date('Y-m-d',strtotime((string)$row['paid_at'])):''));
            $competence=(string)($editOld['competence_month'] ?? (!empty($row['one_off_competence'])?date('Y-m',strtotime((string)$row['one_off_competence'])):''));

            echo '<div class="fl-movement-edit">';
            echo '<div class="fl-movement-edit-head"><div><strong>Editar entrada</strong><small>Data do recebimento define em qual mes o valor entra. Competencia define em qual mes o bonus/extra foi faturado.</small></div><a href="/admin/billing-lab.php?year='.$year.'&month='.$month.'#movement-'.$paymentId.'">Cancelar</a></div>';
            echo '<form method="post" class="fl-movement-edit-form">';
            echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
            echo '<input type="hidden" name="action" value="finance_lab_movement_update">';
            echo '<input type="hidden" name="payment_id" value="'.$paymentId.'">';
            echo '<input type="hidden" name="client_id" value="'.(int)($row['client_id'] ?? 0).'">';
            echo '<input type="hidden" name="return_year" value="'.$year.'">';
            echo '<input type="hidden" name="return_month" value="'.$month.'">';
            if (!empty($row['one_off_id'])) {
                echo '<label><span>Competencia</span><input type="month" name="competence_month" required value="'.finance_lab_e($competence).'"></label>';
            }
            echo '<label><span>Data do recebimento</span><input type="date" name="paid_on" required value="'.finance_lab_e($paidOn).'"></label>';
            echo '<div class="fl-movement-edit-value"><span>Valor</span><strong>'.finance_lab_money($row['amount'] ?? 0).'</strong></div>';
            echo '<button type="submit">Salvar correcao</button>';
            echo '</form></div>';
        }

        echo '</article>';
    }
    echo '</div></section>';
}

function finance_lab_snapshot()
{
    $required = array('billing_clients','billing_contracts','billing_competencies','billing_charges','billing_payments','billing_documents','billing_payment_methods','billing_share_links','billing_proofs','billing_one_offs','billing_document_sequences','billing_document_links','billing_communications');
    $tables = array();
    foreach ($required as $table) {
        $tables[$table] = finance_lab_table_exists($table);
    }

    $errors = array();
    $clients = array();
    if ($tables['billing_clients']) {
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $q = finance_lab_query_all(
            "SELECT b.*,
             (SELECT COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0)
                FROM billing_charges c
                LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
               WHERE c.client_id=b.id AND c.status<>'cancelled') AS open_amount,
             (SELECT COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0)
                FROM billing_charges c
                LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
               WHERE c.client_id=b.id AND c.status<>'cancelled' AND c.due_date<CURDATE()) AS overdue_amount,
             (SELECT MIN(c.due_date)
                FROM billing_charges c
                LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
               WHERE c.client_id=b.id AND c.status<>'cancelled' AND GREATEST(c.amount-".$paidExpr.",0)>0.001) AS next_due,
             (SELECT COALESCE(SUM(ct.monthly_amount),0) FROM billing_contracts ct WHERE ct.client_id=b.id AND ct.status='active') AS recurring_amount
             FROM billing_clients b
             ORDER BY b.active DESC, b.name ASC",
            array()
        );
        if ($q['ok']) {
            $clients = $q['rows'];
        } else {
            $errors[] = 'Clientes: ' . $q['error'];
        }
    }

    if ($clients && $tables['billing_contracts'] && $tables['billing_competencies']) {
        $clock=finance_lab_clock();
        $currentCompetence=$clock->format('Y-m-01');
        $currentMonth=$clock->format('Y-m');
        $nextMonth=$clock->modify('first day of next month')->format('Y-m');

        $recurringQ = finance_lab_query_all(
            "SELECT ct.id,ct.client_id,ct.monthly_amount,ct.billing_day,ct.starts_on,ct.ends_on,
                    CASE WHEN EXISTS(
                        SELECT 1 FROM billing_competencies cp
                        WHERE cp.contract_id=ct.id
                          AND cp.competence_date=?
                    ) THEN 1 ELSE 0 END current_competency_exists
             FROM billing_contracts ct
             JOIN billing_clients cl ON cl.id=ct.client_id
             WHERE ct.status='active'
               AND cl.active=1
               AND ct.monthly_amount>0
               AND ct.billing_day BETWEEN 1 AND 31
             ORDER BY ct.client_id ASC,ct.id ASC",
            array($currentCompetence)
        );

        if ($recurringQ['ok']) {
            $nextAutoByClient = array();

            foreach ($recurringQ['rows'] as $contract) {
                $clientId = (int)($contract['client_id'] ?? 0);
                $contractId = (int)($contract['id'] ?? 0);
                if ($clientId <= 0 || $contractId <= 0) continue;

                $targetMonth = !empty($contract['current_competency_exists']) ? $nextMonth : $currentMonth;

                $startsOn = trim((string)($contract['starts_on'] ?? ''));
                $endsOn = trim((string)($contract['ends_on'] ?? ''));
                if ($startsOn !== '' && substr($startsOn,0,7) > $targetMonth) {
                    $targetMonth = substr($startsOn,0,7);
                }

                try {
                    $candidate = finance_lab_recurring_due_date($targetMonth,(int)$contract['billing_day']);
                } catch (Throwable $e) {
                    continue;
                }

                if ($startsOn !== '' && $candidate < $startsOn) {
                    if (substr($startsOn,0,7) === $targetMonth) continue;
                }
                if ($endsOn !== '' && $candidate > $endsOn) continue;

                if (!isset($nextAutoByClient[$clientId]) || $candidate < $nextAutoByClient[$clientId]) {
                    $nextAutoByClient[$clientId] = $candidate;
                }

            }

            foreach ($clients as &$clientRow) {
                $cid = (int)($clientRow['id'] ?? 0);
                $clientRow['next_auto_due'] = $nextAutoByClient[$cid] ?? null;
            }
            unset($clientRow);
        } else {
            $errors[] = 'Recorrencias: ' . $recurringQ['error'];
        }
    }

    $metrics = array(
        'clients'=>count($clients),
        'active_clients'=>0,
        'clients_with_open'=>0,
        'clients_overdue'=>0,
        'open'=>0.0,
        'overdue'=>0.0,
        'paid_month'=>0.0,
        'recurring'=>0.0,
        'one_off_month'=>0.0,
        'bonus_month'=>0.0,
        'one_off_received_month'=>0.0,
        'next_due_date'=>'',
        'next_due_amount'=>0.0,
        'next_due_clients'=>0
    );
    foreach ($clients as $client) {
        if ((int)($client['active'] ?? 0) === 1) {
            $metrics['active_clients']++;
        }
        if ((float)($client['open_amount'] ?? 0) > 0.001) {
            $metrics['clients_with_open']++;
        }
        if ((float)($client['overdue_amount'] ?? 0) > 0.001) {
            $metrics['clients_overdue']++;
        }
    }

    if ($tables['billing_charges']) {
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $q = finance_lab_query_value("SELECT COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0) FROM billing_charges c LEFT JOIN billing_competencies cp ON cp.id=c.competency_id WHERE c.status<>'cancelled'", array());
        if ($q['ok']) { $metrics['open'] = (float)$q['value']; } else { $errors[] = 'A receber: '.$q['error']; }

        $q = finance_lab_query_value("SELECT COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0) FROM billing_charges c LEFT JOIN billing_competencies cp ON cp.id=c.competency_id WHERE c.status<>'cancelled' AND c.due_date<CURDATE()", array());
        if ($q['ok']) { $metrics['overdue'] = (float)$q['value']; } else { $errors[] = 'Vencidos: '.$q['error']; }

        $q = finance_lab_query_all(
            "SELECT c.due_date,
                    COUNT(DISTINCT c.client_id) client_count,
                    COALESCE(SUM(GREATEST(c.amount-".$paidExpr.",0)),0) due_amount
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             WHERE c.status<>'cancelled'
               AND GREATEST(c.amount-".$paidExpr.",0)>0.001
               AND c.due_date>=CURDATE()
             GROUP BY c.due_date
             HAVING due_amount>0
             ORDER BY c.due_date ASC
             LIMIT 1",
            array()
        );
        if ($q['ok'] && !empty($q['rows'])) {
            $metrics['next_due_date'] = (string)($q['rows'][0]['due_date'] ?? '');
            $metrics['next_due_amount'] = (float)($q['rows'][0]['due_amount'] ?? 0);
            $metrics['next_due_clients'] = (int)($q['rows'][0]['client_count'] ?? 0);
        } elseif (!$q['ok']) {
            $errors[] = 'Proximo vencimento: '.$q['error'];
        }
    }

    if ($tables['billing_payments']) {
        $q = finance_lab_query_value("SELECT COALESCE(SUM(amount),0) FROM billing_payments WHERE paid_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')", array());
        if ($q['ok']) { $metrics['paid_month'] = (float)$q['value']; } else { $errors[] = 'Recebido: '.$q['error']; }
    }

    if ($tables['billing_contracts']) {
        $q = finance_lab_query_value("SELECT COALESCE(SUM(monthly_amount),0) FROM billing_contracts WHERE status='active'", array());
        if ($q['ok']) { $metrics['recurring'] = (float)$q['value']; } else { $errors[] = 'Recorrencia: '.$q['error']; }
    }

    if ($tables['billing_one_offs']) {
        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(amount),0) FROM billing_one_offs
             WHERE competence_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01')
               AND competence_date<DATE_ADD(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL 1 MONTH)
               AND status<>'cancelled'",
            array()
        );
        if ($q['ok']) { $metrics['one_off_month'] = (float)$q['value']; } else { $errors[] = 'Avulsos do mes: '.$q['error']; }

        $q = finance_lab_query_value(
            "SELECT COALESCE(SUM(amount),0) FROM billing_one_offs
             WHERE entry_type='bonus'
               AND competence_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01')
               AND competence_date<DATE_ADD(DATE_FORMAT(CURDATE(),'%Y-%m-01'), INTERVAL 1 MONTH)
               AND status<>'cancelled'",
            array()
        );
        if ($q['ok']) { $metrics['bonus_month'] = (float)$q['value']; } else { $errors[] = 'Bonus do mes: '.$q['error']; }

        if ($tables['billing_payments']) {
            $q = finance_lab_query_value(
                "SELECT COALESCE(SUM(p.amount),0)
                 FROM billing_payments p
                 JOIN billing_charges c ON c.id=p.charge_id
                 WHERE c.one_off_id IS NOT NULL
                   AND p.paid_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')",
                array()
            );
            if ($q['ok']) { $metrics['one_off_received_month'] = (float)$q['value']; } else { $errors[] = 'Avulsos recebidos: '.$q['error']; }
        }
    }

    $paymentMethods = array();
    if (!empty($tables['billing_payment_methods'])) {
        $q = finance_lab_query_all("SELECT * FROM billing_payment_methods ORDER BY active DESC,sort_order ASC,id ASC", array());
        if ($q['ok']) $paymentMethods = $q['rows']; else $errors[] = 'Formas de pagamento: '.$q['error'];
    }

    return array('tables'=>$tables, 'clients'=>$clients, 'metrics'=>$metrics, 'errors'=>$errors, 'payment_methods'=>$paymentMethods);
}

function finance_lab_client($clientId)
{
    $clientId = (int)$clientId;
    if ($clientId <= 0 || !finance_lab_table_exists('billing_clients')) {
        return null;
    }

    $q = finance_lab_query_all("SELECT * FROM billing_clients WHERE id=? LIMIT 1", array($clientId));
    if (!$q['ok'] || !$q['rows']) {
        return null;
    }

    $client = $q['rows'][0];
    $client['charges'] = array();
    $client['payments'] = array();
    $client['contracts'] = array();
    $client['competencies'] = array();
    $client['documents'] = array();
    $client['proofs'] = array();
    $client['one_offs'] = array();

    if (finance_lab_table_exists('billing_charges')) {
        $paidExpr=finance_payment_effective_paid_sql('c','cp');
        $q = finance_lab_query_all(
            "SELECT c.*,
                    ".$paidExpr." paid_amount
             FROM billing_charges c
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             WHERE c.client_id=?
             ORDER BY c.due_date DESC,c.id DESC",
            array($clientId)
        );
        if ($q['ok']) { $client['charges'] = $q['rows']; }
    }
    if (finance_lab_table_exists('billing_payments')) {
        $q = finance_lab_query_all(
            "SELECT p.*,c.description,c.category,c.one_off_id,c.competency_id,
                    o.title one_off_title,o.entry_type one_off_type,
                    cp.competence_date,ct.title contract_title
             FROM billing_payments p
             LEFT JOIN billing_charges c ON c.id=p.charge_id
             LEFT JOIN billing_one_offs o ON o.id=c.one_off_id
             LEFT JOIN billing_competencies cp ON cp.id=c.competency_id
             LEFT JOIN billing_contracts ct ON ct.id=c.contract_id
             WHERE p.client_id=?
             ORDER BY p.paid_at DESC,p.id DESC",
            array($clientId)
        );
        if ($q['ok']) { $client['payments'] = $q['rows']; }
    }
    if (finance_lab_table_exists('billing_contracts')) {
        $q = finance_lab_query_all("SELECT * FROM billing_contracts WHERE client_id=? ORDER BY id DESC", array($clientId));
        if ($q['ok']) {
            $client['contracts'] = $q['rows'];
            foreach ($client['contracts'] as &$contract) {
                $contract['services'] = array();
            }
            unset($contract);

            if ($client['contracts'] && finance_lab_table_exists('billing_contract_services')) {
                $sq = finance_lab_query_all(
                    "SELECT s.contract_id,s.service_name
                     FROM billing_contract_services s
                     JOIN billing_contracts c ON c.id=s.contract_id
                     WHERE c.client_id=?
                     ORDER BY s.id ASC",
                    array($clientId)
                );
                if ($sq['ok']) {
                    $serviceMap = array();
                    foreach ($sq['rows'] as $row) {
                        $cid = (int)$row['contract_id'];
                        if (!isset($serviceMap[$cid])) $serviceMap[$cid] = array();
                        $serviceMap[$cid][] = (string)$row['service_name'];
                    }
                    foreach ($client['contracts'] as &$contract) {
                        $cid = (int)$contract['id'];
                        if (isset($serviceMap[$cid])) $contract['services'] = $serviceMap[$cid];
                    }
                    unset($contract);
                }
            }
        }
    }
    if (finance_lab_table_exists('billing_competencies')) {
        $q = finance_lab_query_all(
            "SELECT cp.*,ct.title contract_title
             FROM billing_competencies cp
             LEFT JOIN billing_contracts ct ON ct.id=cp.contract_id
             WHERE cp.client_id=?
             ORDER BY cp.competence_date DESC,cp.id DESC",
            array($clientId)
        );
        if ($q['ok']) {
            $client['competencies'] = $q['rows'];
            $chargeMap = array();
            foreach ($client['charges'] as $charge) {
                $cid = (int)($charge['competency_id'] ?? 0);
                if ($cid <= 0) continue;
                if (!isset($chargeMap[$cid])) $chargeMap[$cid] = array();
                $chargeMap[$cid][] = $charge;
            }
            foreach ($client['competencies'] as &$competency) {
                $cid = (int)$competency['id'];
                $competency['installments'] = $chargeMap[$cid] ?? array();
            }
            unset($competency);
        }
    }
    if (finance_lab_table_exists('billing_one_offs')) {
        $q = finance_lab_query_all(
            "SELECT o.*,
                    sc.name source_client_name,sc.company_name source_company_name,
                    COALESCE((SELECT SUM(p.amount) FROM billing_payments p WHERE p.charge_id=o.charge_id),0) paid_amount
             FROM billing_one_offs o
             LEFT JOIN billing_clients sc ON sc.id=o.source_client_id
             WHERE o.client_id=?
             ORDER BY o.competence_date DESC,o.id DESC",
            array($clientId)
        );
        if ($q['ok']) { $client['one_offs'] = $q['rows']; }
    }

    if (finance_lab_table_exists('billing_documents')) {
        $q = finance_lab_query_all("SELECT * FROM billing_documents WHERE client_id=? ORDER BY created_at DESC,id DESC", array($clientId));
        if ($q['ok']) {
            $client['documents'] = $q['rows'];

            $receiptMap = array();
            $statementMap = array();
            foreach ($client['documents'] as $document) {
                if ((string)($document['status'] ?? 'active') !== 'active') continue;
                if ((string)($document['document_type'] ?? '') === 'receipt' && !empty($document['payment_id'])) {
                    $receiptMap[(int)$document['payment_id']] = $document;
                }
                if ((string)($document['document_type'] ?? '') === 'billing_statement' && !empty($document['charge_id'])) {
                    $cid=(int)$document['charge_id'];
                    if (!isset($statementMap[$cid])) $statementMap[$cid]=array();
                    $statementMap[$cid][]=$document;
                }
            }

            foreach ($client['payments'] as &$payment) {
                $payment['receipt_document'] = $receiptMap[(int)$payment['id']] ?? null;
            }
            unset($payment);

            foreach ($client['competencies'] as &$competency) {
                foreach ($competency['installments'] as &$installment) {
                    $installment['statement_documents'] = $statementMap[(int)$installment['id']] ?? array();
                }
                unset($installment);
            }
            unset($competency);

            foreach ($client['one_offs'] as &$oneOff) {
                $oneOff['statement_documents'] = $statementMap[(int)($oneOff['charge_id'] ?? 0)] ?? array();
            }
            unset($oneOff);
        }
    }

    if (finance_lab_table_exists('billing_proofs')) {
        $q = finance_lab_query_all(
            "SELECT pr.*,pm.label payment_method_label
             FROM billing_proofs pr
             LEFT JOIN billing_payment_methods pm ON pm.id=pr.payment_method_id
             WHERE pr.client_id=?
             ORDER BY pr.uploaded_at DESC,pr.id DESC",
            array($clientId)
        );
        if ($q['ok']) {
            $client['proofs'] = $q['rows'];
            $proofMap = array();
            foreach ($client['proofs'] as $proof) {
                $chargeId = (int)$proof['charge_id'];
                if (!isset($proofMap[$chargeId])) $proofMap[$chargeId] = array();
                $proofMap[$chargeId][] = $proof;
            }
            foreach ($client['competencies'] as &$competency) {
                foreach ($competency['installments'] as &$installment) {
                    $installment['proofs'] = $proofMap[(int)$installment['id']] ?? array();
                }
                unset($installment);
            }
            unset($competency);
        }
    }

    return $client;
}

function finance_lab_render_status($snapshot)
{
    $total = count($snapshot['tables']);
    $healthy = 0;
    foreach ($snapshot['tables'] as $ok) {
        if ($ok) $healthy++;
    }

    $hasErrors = !empty($snapshot['errors']);
    $allOk = $total > 0 && $healthy === $total && !$hasErrors;
    $stateClass = $allOk ? 'ok' : 'bad';
    $stateLabel = $allOk ? 'Status geral · OK' : 'Status geral · ATENCAO';

    echo '<section class="fl-health '.$stateClass.'" id="finance-health">';
    echo '<div class="fl-health-main">';
    echo '<span class="fl-health-label">BANCO FINANCEIRO</span>';
    echo '<span class="fl-health-dot" aria-hidden="true"></span>';
    echo '<strong>'.finance_lab_e($stateLabel).'</strong>';
    echo '<small>'.(int)$healthy.'/'.(int)$total.' verificacoes concluidas</small>';
    echo '</div>';

    echo '<details class="fl-health-details"'.(!$allOk?' open':'').'>';
    echo '<summary>Ver diagnostico detalhado</summary>';
    echo '<div class="fl-table-status">';
    foreach ($snapshot['tables'] as $table=>$ok) {
        echo '<span class="'.($ok?'ok':'bad').'"><i></i>'.finance_lab_e($table).'</span>';
    }
    echo '</div>';

    if ($snapshot['errors']) {
        echo '<div class="fl-errors">';
        foreach ($snapshot['errors'] as $error) {
            echo '<p>'.finance_lab_e($error).'</p>';
        }
        echo '</div>';
    }
    echo '</details>';
    echo '</section>';
}

function finance_lab_render_clients($snapshot)
{
    $formError = (string)($_SESSION['finance_lab_error'] ?? '');
    $old = is_array($_SESSION['finance_lab_old'] ?? null) ? $_SESSION['finance_lab_old'] : array();
    unset($_SESSION['finance_lab_error'], $_SESSION['finance_lab_old']);

    echo '<section class="fl-card" id="finance-clients">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">CARTEIRA</span><h2>Clientes</h2><p>Nesta etapa, somente o cadastro de clientes esta habilitado. Os demais dados continuam protegidos.</p></div><strong class="fl-count">'.count($snapshot['clients']).'</strong></div>';

    if ((string)($_GET['saved'] ?? '') === '1') {
        echo '<div class="fl-success">Cliente salvo no banco e aberto na Ficha 360º.</div>';
    }
    if ($formError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($formError).'</p></div>';
    }

    $openForm = !$snapshot['clients'] || $formError !== '' || (string)($_GET['create'] ?? '') === '1';
    echo '<details class="fl-create"'.($openForm ? ' open' : '').'>';
    echo '<summary>+ Novo cliente</summary>';
    echo '<form method="post" class="fl-client-form">';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
    echo '<input type="hidden" name="action" value="finance_lab_client_create">';
    echo '<div class="fl-form-grid">';
    echo '<label><span>Nome do cliente *</span><input name="name" required maxlength="190" value="'.finance_lab_e($old['name'] ?? '').'"></label>';
    echo '<label><span>Empresa</span><input name="company_name" maxlength="190" value="'.finance_lab_e($old['company_name'] ?? '').'"></label>';
    echo '<label><span>WhatsApp</span><input name="whatsapp" placeholder="5511999999999" maxlength="40" value="'.finance_lab_e($old['whatsapp'] ?? '').'"></label>';
    echo '<label><span>E-mail</span><input type="email" name="email" maxlength="190" value="'.finance_lab_e($old['email'] ?? '').'"></label>';
    echo '<label><span>Documento</span><input name="document" maxlength="40" value="'.finance_lab_e($old['document'] ?? '').'"></label>';
    echo '<label><span>Telefone</span><input name="phone" maxlength="40" value="'.finance_lab_e($old['phone'] ?? '').'"></label>';
    echo '</div>';
    echo '<label class="fl-full"><span>Observacoes</span><textarea name="notes" rows="3">'.finance_lab_e($old['notes'] ?? '').'</textarea></label>';
    echo '<div class="fl-form-actions"><button type="submit">Salvar cliente</button><small>Somente billing_clients sera alterada.</small></div>';
    echo '</form></details>';

    echo '<div class="fl-search"><input type="search" placeholder="Buscar cliente, empresa ou e-mail" data-finance-search></div>';
    echo '<div class="fl-client-grid">';
    if (!$snapshot['clients']) {
        echo '<div class="fl-empty">Nenhum registro encontrado em <code>billing_clients</code>.</div>';
    }
    foreach ($snapshot['clients'] as $client) {
        $search = strtolower((string)($client['name'] ?? '').' '.(string)($client['company_name'] ?? '').' '.(string)($client['email'] ?? ''));
        $url = '/admin/billing-lab.php?client='.(int)$client['id'];
        if (isset($_GET['year'])) $url .= '&year='.(int)$_GET['year'];
        if (isset($_GET['month'])) $url .= '&month='.(int)$_GET['month'];
        echo '<a class="fl-client fl-client-v2" data-finance-client data-search="'.finance_lab_e($search).'" href="'.finance_lab_e($url).'">';
        $clientEmail=trim((string)($client['email']??''));
        $emailValid=$clientEmail!==''&&filter_var($clientEmail,FILTER_VALIDATE_EMAIL);
        echo '<span class="fl-client-identity"><strong>'.finance_lab_e($client['name'] ?? 'Cliente').'</strong><small>'.finance_lab_e(($client['company_name'] ?? '') ?: 'Sem empresa').'</small><small class="fl-client-email '.($emailValid?'ok':'missing').'">'.($emailValid?'E-mail: '.finance_lab_e($clientEmail):'SEM E-MAIL DE COBRANCA').'</small></span>';
        echo '<div class="fl-client-finance">';
        echo '<span><small>Mensal</small><b>'.finance_lab_money($client['recurring_amount'] ?? 0).'</b></span>';
        echo '<span class="fl-client-open'.(((float)($client['open_amount'] ?? 0))>0.001?' has-open':'').'"><small>Em aberto</small><b>'.finance_lab_money($client['open_amount'] ?? 0).'</b></span>';
        echo '</div>';
        if ((int)($client['active'] ?? 0) === 1) {
            echo '<em>Ativo';
        } else {
            echo '<em>Inativo';
        }
        $timing=array();
        if (!empty($client['next_due'])) {
            $timing[]='próximo vencimento '.date('d/m/Y', strtotime((string)$client['next_due']));
        }
        if (!empty($client['next_auto_due']) && (float)($client['recurring_amount'] ?? 0)>0.001) {
            $timing[]='próxima geração automática '.date('d/m/Y', strtotime((string)$client['next_auto_due']));
        }

        if(!$timing && (float)($client['open_amount'] ?? 0)<=0.001) {
            $timing[]='sem saldo em aberto';
        }
        if($timing) echo ' · '.finance_lab_e(implode(' · ',$timing));
        echo '</em></a>';
    }
    echo '</div></section>';
}

function finance_lab_render_client($client)
{
    $sandboxCleaned=is_array($_SESSION['finance_lab_mp_sandbox_cleaned']??null)?$_SESSION['finance_lab_mp_sandbox_cleaned']:array();
    unset($_SESSION['finance_lab_mp_sandbox_cleaned']);

    $clientEditError=(string)($_SESSION['finance_lab_client_edit_error'] ?? '');
    $clientEditOld=is_array($_SESSION['finance_lab_client_edit_old'] ?? null)?$_SESSION['finance_lab_client_edit_old']:array();
    unset($_SESSION['finance_lab_client_edit_error'],$_SESSION['finance_lab_client_edit_old']);

    $contractError = (string)($_SESSION['finance_lab_contract_error'] ?? '');
    $contractOld = is_array($_SESSION['finance_lab_contract_old'] ?? null) ? $_SESSION['finance_lab_contract_old'] : array();
    unset($_SESSION['finance_lab_contract_error'], $_SESSION['finance_lab_contract_old']);

    $chargeError = (string)($_SESSION['finance_lab_charge_error'] ?? '');
    $chargeOld = is_array($_SESSION['finance_lab_charge_old'] ?? null) ? $_SESSION['finance_lab_charge_old'] : array();
    unset($_SESSION['finance_lab_charge_error'], $_SESSION['finance_lab_charge_old']);

    $shareError = (string)($_SESSION['finance_lab_share_error'] ?? '');
    $shareReady = is_array($_SESSION['finance_lab_share_ready'] ?? null) ? $_SESSION['finance_lab_share_ready'] : array();
    unset($_SESSION['finance_lab_share_error'], $_SESSION['finance_lab_share_ready']);

    $oneOffError = (string)($_SESSION['finance_lab_one_off_error'] ?? '');
    $oneOffOld = is_array($_SESSION['finance_lab_one_off_old'] ?? null) ? $_SESSION['finance_lab_one_off_old'] : array();
    unset($_SESSION['finance_lab_one_off_error'], $_SESSION['finance_lab_one_off_old']);

    $oneOffEditError = (string)($_SESSION['finance_lab_one_off_edit_error'] ?? '');
    $oneOffEditOld = is_array($_SESSION['finance_lab_one_off_edit_old'] ?? null) ? $_SESSION['finance_lab_one_off_edit_old'] : array();
    $oneOffEditId = (int)($_SESSION['finance_lab_one_off_edit_id'] ?? ($_GET['edit_one_off'] ?? 0));
    unset($_SESSION['finance_lab_one_off_edit_error'], $_SESSION['finance_lab_one_off_edit_old'], $_SESSION['finance_lab_one_off_edit_id']);

    $manualPaymentError = (string)($_SESSION['finance_lab_manual_payment_error'] ?? '');
    unset($_SESSION['finance_lab_manual_payment_error']);

    $documentError = (string)($_SESSION['finance_lab_document_error'] ?? '');
    $documentReady = is_array($_SESSION['finance_lab_document_ready'] ?? null) ? $_SESSION['finance_lab_document_ready'] : array();
    $documentShareReady = is_array($_SESSION['finance_lab_document_share_ready'] ?? null) ? $_SESSION['finance_lab_document_share_ready'] : array();
    unset($_SESSION['finance_lab_document_error'], $_SESSION['finance_lab_document_ready'], $_SESSION['finance_lab_document_share_ready']);

    $serviceCatalog = array(
        'Criacao/Manutencao de Sites',
        'Google Ads',
        'Meta Ads',
        'SEO',
        'Google Perfil da Empresa',
        'Gestao de Redes Sociais',
        'Identidade Visual/Logotipo',
        'Presenca Digital',
        'Outro/Personalizado'
    );

    $editContractId = (int)($_GET['edit_contract'] ?? 0);
    $editingContract = null;
    if ($editContractId > 0) {
        foreach ($client['contracts'] as $candidate) {
            if ((int)($candidate['id'] ?? 0) === $editContractId) {
                $editingContract = $candidate;
                break;
            }
        }
    }

    if ($editingContract && !$contractOld) {
        $selected = array();
        $custom = '';
        $existingServices = is_array($editingContract['services'] ?? null) ? $editingContract['services'] : array();
        foreach ($existingServices as $serviceName) {
            $serviceName = (string)$serviceName;
            if (in_array($serviceName,$serviceCatalog,true) && $serviceName !== 'Outro/Personalizado') {
                $selected[] = $serviceName;
            } else {
                $selected[] = 'Outro/Personalizado';
                if ($custom === '') $custom = $serviceName;
            }
        }
        if (!$selected && !empty($editingContract['title'])) {
            $title = (string)$editingContract['title'];
            if (in_array($title,$serviceCatalog,true)) $selected[] = $title;
            else {
                $selected[] = 'Outro/Personalizado';
                $custom = $title;
            }
        }
        $contractOld = array(
            'services'=>array_values(array_unique($selected)),
            'custom_service'=>$custom,
            'monthly_amount'=>number_format((float)($editingContract['monthly_amount'] ?? 0),2,',','.'),
            'billing_day'=>(string)($editingContract['billing_day'] ?? ''),
            'starts_on'=>(string)($editingContract['starts_on'] ?? ''),
            'description'=>(string)($editingContract['description'] ?? ''),
            'status'=>(string)($editingContract['status'] ?? 'active')
        );
    }

    $editingOneOff = null;
    if ($oneOffEditId > 0) {
        foreach ($client['one_offs'] as $candidate) {
            if ((int)($candidate['id'] ?? 0) === $oneOffEditId) {
                $editingOneOff = $candidate;
                break;
            }
        }
    }
    if ($editingOneOff && !$oneOffEditOld) {
        $oneOffEditOld = array(
            'source_client_id'=>(string)($editingOneOff['source_client_id'] ?? ''),
            'entry_type'=>(string)($editingOneOff['entry_type'] ?? 'extra_service'),
            'title'=>(string)($editingOneOff['title'] ?? ''),
            'amount'=>number_format((float)($editingOneOff['amount'] ?? 0),2,',','.'),
            'competence_month'=>!empty($editingOneOff['competence_date'])?date('Y-m',strtotime((string)$editingOneOff['competence_date'])):date('Y-m'),
            'due_date'=>(string)($editingOneOff['due_date'] ?? ''),
            'description'=>(string)($editingOneOff['description'] ?? '')
        );
    }

    $open = 0.0;
    $overdue = 0.0;
    $today=finance_lab_clock()->format('Y-m-d');
    foreach ($client['charges'] as $charge) {
        if ((string)($charge['status'] ?? '') === 'cancelled') continue;
        $remaining = max(0.0,(float)($charge['amount'] ?? 0) - (float)($charge['paid_amount'] ?? 0));
        if($remaining<=0.001) continue;
        $open += $remaining;
        if (!empty($charge['due_date']) && (string)$charge['due_date'] < $today) {
            $overdue += $remaining;
        }
    }

    $backUrl = '/admin/billing-lab.php';
    $backQuery = array();
    if (isset($_GET['year'])) $backQuery['year'] = (int)$_GET['year'];
    if (isset($_GET['month'])) $backQuery['month'] = (int)$_GET['month'];
    if ($backQuery) $backUrl .= '?' . http_build_query($backQuery);
    echo '<a class="fl-back" href="'.finance_lab_e($backUrl).'">← Voltar para clientes</a>';
    if ((string)($_GET['saved'] ?? '') === '1') {
        echo '<div class="fl-success">Cliente salvo no banco com sucesso. Esta ficha foi aberta a partir do registro persistido.</div>';
    }
    if ((string)($_GET['contract_saved'] ?? '') === '1') {
        echo '<div class="fl-success">Contrato salvo no banco com sucesso e vinculado a este cliente.</div>';
    }
    if ((string)($_GET['contract_updated'] ?? '') === '1') {
        echo '<div class="fl-success">Contrato atualizado com sucesso. O mesmo ID foi preservado e a alteracao foi auditada.</div>';
    }
    if ((string)($_GET['charge_saved'] ?? '') === '1') {
        echo '<div class="fl-success">Cobranca mensal salva com sucesso. A competencia e suas parcelas foram persistidas.</div>';
    }
    if ((string)($_GET['payment_confirmed'] ?? '') === '1') {
        echo '<div class="fl-success">Pagamento confirmado. A parcela, o saldo e a competencia foram recalculados.</div>';
    }
    if ((string)($_GET['proof_rejected'] ?? '') === '1') {
        echo '<div class="fl-success">Comprovante rejeitado e mantido no historico. A cobranca continua em aberto.</div>';
    }
    if ((string)($_GET['one_off_saved'] ?? '') === '1') {
        echo '<div class="fl-success">Lancamento avulso salvo. Ele entrou nos indicadores sem alterar a receita recorrente do contrato.</div>';
    }
    if ((string)($_GET['one_off_received'] ?? '') === '1') {
        echo '<div class="fl-success">Recebimento avulso registrado e contabilizado no mes.</div>';
    }
    if ((string)($_GET['one_off_updated'] ?? '') === '1') {
        echo '<div class="fl-success">Lancamento atualizado. Origem, dados e valores foram reorganizados sem apagar o historico de pagamentos.</div>';
    }
    if ((string)($_GET['manual_payment_saved'] ?? '') === '1') {
        echo '<div class="fl-success">Pagamento manual registrado na data informada. O saldo e os indicadores foram recalculados.</div>';
    }
    if ($contractError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($contractError).'</p></div>';
    }
    if ($shareError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($shareError).'</p></div>';
    }
    if ($oneOffError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($oneOffError).'</p></div>';
    }
    if ($oneOffEditError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($oneOffEditError).'</p></div>';
    }
    if ($manualPaymentError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($manualPaymentError).'</p></div>';
    }
    if ($documentError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($documentError).'</p></div>';
    }
    if ((string)($_GET['document_saved'] ?? '') === '1' && !empty($documentReady['document'])) {
        $readyDoc=$documentReady['document'];
        echo '<div class="fl-success">Documento '.finance_lab_e($readyDoc['document_number'] ?? '').(!empty($documentReady['existing'])?' ja existia e foi reutilizado.':' gerado e salvo no historico.').'</div>';
    }
    echo '<section class="fl-client-hero"><div><span class="fl-kicker">FICHA 360º · CLIENTE PERSISTIDO</span><h1>'.finance_lab_e($client['name'] ?? 'Cliente').'</h1><p>'.finance_lab_e(($client['responsible_name'] ?? '') ?: ($client['company_name'] ?? '') ?: ($client['email'] ?? '')).'</p></div><span class="fl-badge">'.(((int)($client['active'] ?? 0)===1)?'ATIVO':'INATIVO').'</span></section>';

    $prospectorLeadId=(int)($client['prospector_lead_id']??0);
    if($prospectorLeadId>0){
        $prospectorHistory=json_decode((string)($client['prospector_history_json']??''),true);
        if(!is_array($prospectorHistory)) $prospectorHistory=array();
        $prospectorLead=is_array($prospectorHistory['lead']??null)?$prospectorHistory['lead']:array();
        $prospectorCommercial=is_array($prospectorHistory['commercial']??null)?$prospectorHistory['commercial']:array();
        $prospectorTechnical=is_array($prospectorHistory['technical']??null)?$prospectorHistory['technical']:array();
        $scanHistory=is_array($prospectorTechnical['scan_history']??null)?$prospectorTechnical['scan_history']:array();
        $originScan=(int)($client['prospector_site_intelligence_scan_id']??0);
        $originScore=(int)($prospectorLead['score']??0);
        $firstFound=trim((string)($prospectorLead['first_found_at']??''));
        $linkedAt=trim((string)($client['prospector_linked_at']??''));
        $opportunities=array_slice(array_values(array_filter(array_map('strval',(array)($prospectorCommercial['opportunities']??array())))),0,3);

        echo '<section class="fl-card fl-prospector-origin">';
        echo '<div class="fl-card-head"><div><span class="fl-kicker">ORIGEM COMERCIAL · PROSPECTOR</span><h2>Histórico preservado desde a prospecção</h2><p>O cliente continua ligado ao diagnóstico, ao Score Cotativa e à memória técnica que existiam antes da conversão.</p></div><span class="fl-prospector-origin-badge">VINCULADO</span></div>';
        echo '<div class="fl-prospector-origin-grid">';
        echo '<article><span>Lead de origem</span><strong>#'.$prospectorLeadId.'</strong></article>';
        echo '<article><span>Score na conversão</span><strong>'.$originScore.'/100</strong></article>';
        echo '<article><span>Scans preservados</span><strong>'.count($scanHistory).'</strong></article>';
        echo '<article><span>Scan de origem</span><strong>'.($originScan>0?'#'.$originScan:'Sem scan').'</strong></article>';
        echo '</div>';

        $timeline=array();
        if($firstFound!=='') $timeline[]='Encontrado em '.date('d/m/Y H:i',strtotime($firstFound));
        if($linkedAt!=='') $timeline[]='Convertido em '.date('d/m/Y H:i',strtotime($linkedAt));
        if($timeline) echo '<p class="fl-prospector-origin-time">'.finance_lab_e(implode(' · ',$timeline)).'</p>';

        if($opportunities){
            echo '<details class="fl-prospector-origin-details"><summary>Ver memória comercial trazida do Prospector</summary><ul>';
            foreach($opportunities as $item) echo '<li>'.finance_lab_e($item).'</li>';
            echo '</ul></details>';
        }

        echo '<div class="fl-prospector-origin-actions"><a href="/admin/?page=prospector">Abrir Prospector</a>';
        if($originScan>0) echo '<a href="/admin/?page=site-intelligence&amp;scan='.$originScan.'">Abrir diagnóstico técnico</a>';
        echo '</div></section>';
    }

    $billingEmail=trim((string)($client['email']??''));
    $billingEmailValid=$billingEmail!==''&&filter_var($billingEmail,FILTER_VALIDATE_EMAIL);
    $smtpCfg=function_exists('finance_mailer_public_config')?finance_mailer_public_config():array();
    $smtpAuto=!empty($smtpCfg['enabled'])&&!empty($smtpCfg['auto_enabled'])&&!empty($smtpCfg['last_test_ok_at']);
    $mailStatus=$billingEmailValid?($smtpAuto?'APTO PARA ENVIO AUTOMATICO':'E-MAIL CADASTRADO'):'SEM E-MAIL';
    $mailClass=$billingEmailValid?'ok':'bad';
    $editOpen=$clientEditError!==''||(string)($_GET['edit_client']??'')==='1';
    $editData=$clientEditOld?:$client;

    echo '<section class="fl-card fl-client-contact" id="client-contact">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">CONTATO DE COBRANCA</span><h2>Dados que recebem os avisos</h2><p>Confira principalmente o e-mail antes de manter o envio automatico ativo.</p></div><span class="fl-contact-mail-status '.$mailClass.'">'.finance_lab_e($mailStatus).'</span></div>';
    if($clientEditError!=='') echo '<div class="fl-errors"><p>'.finance_lab_e($clientEditError).'</p></div>';
    if((string)($_GET['client_updated']??'')==='1') echo '<div class="fl-success">Cadastro do cliente atualizado.</div>';
    echo '<div class="fl-contact-grid">';
    echo '<article><span>E-mail de cobranca</span><strong>'.($billingEmailValid?finance_lab_e($billingEmail):'Nao cadastrado').'</strong></article>';
    echo '<article><span>WhatsApp</span><strong>'.finance_lab_e(trim((string)($client['whatsapp']??'')) ?: 'Nao cadastrado').'</strong></article>';
    echo '<article><span>Telefone</span><strong>'.finance_lab_e(trim((string)($client['phone']??'')) ?: 'Nao cadastrado').'</strong></article>';
    echo '<article><span>Documento</span><strong>'.finance_lab_e(trim((string)($client['document']??'')) ?: 'Nao cadastrado').'</strong></article>';
    echo '</div>';

    echo '<details class="fl-create fl-client-edit"'.($editOpen?' open':'').'>';
    echo '<summary>Editar cadastro</summary>';
    echo '<form method="post" class="fl-client-form">';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
    echo '<input type="hidden" name="action" value="finance_lab_client_update">';
    echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';
    echo '<div class="fl-form-grid">';
    echo '<label><span>Nome do cliente *</span><input name="name" required maxlength="190" value="'.finance_lab_e($editData['name']??'').'"></label>';
    echo '<label><span>Empresa</span><input name="company_name" maxlength="190" value="'.finance_lab_e($editData['company_name']??'').'"></label>';
    echo '<label><span>E-mail de cobranca</span><input type="email" name="email" maxlength="190" value="'.finance_lab_e($editData['email']??'').'" placeholder="cliente@empresa.com"></label>';
    echo '<label><span>WhatsApp</span><input name="whatsapp" maxlength="40" value="'.finance_lab_e($editData['whatsapp']??'').'" placeholder="5511999999999"></label>';
    echo '<label><span>Telefone</span><input name="phone" maxlength="40" value="'.finance_lab_e($editData['phone']??'').'"></label>';
    echo '<label><span>Documento</span><input name="document" maxlength="40" value="'.finance_lab_e($editData['document']??'').'"></label>';
    echo '</div>';
    echo '<label class="fl-full"><span>Observacoes</span><textarea name="notes" rows="3">'.finance_lab_e($editData['notes']??'').'</textarea></label>';
    echo '<label class="fl-client-active"><input type="checkbox" name="active" value="1"'.(!empty($editData['active'])?' checked':'').'> Cliente ativo</label>';
    echo '<div class="fl-form-actions"><button type="submit">Salvar cadastro</button><small>Este e-mail sera usado pela regua automatica de cobranca.</small></div>';
    echo '</form></details>';
    echo '</section>';

    if($sandboxCleaned && (int)($sandboxCleaned['client_id']??0)===(int)$client['id']){
        echo '<div class="fl-comms-ok">Pagamento TESTE removido. Recibo invalidado e cobranca recalculada.</div>';
    }

    echo '<div class="fl-metrics">';
    echo '<article><span>Em aberto</span><strong>'.finance_lab_money($open).'</strong></article>';
    echo '<article><span>Vencido</span><strong>'.finance_lab_money($overdue).'</strong></article>';
    echo '<article><span>Contratos</span><strong>'.count($client['contracts']).'</strong></article>';
    echo '<article><span>Pagamentos</span><strong>'.count($client['payments']).'</strong></article>';
    echo '<article><span>Documentos</span><strong>'.count($client['documents']).'</strong></article>';
    echo '</div>';

    $oneOffTypes = finance_lab_one_off_types();
    $methodRows = array();
    if (finance_lab_table_exists('billing_payment_methods')) {
        $mq = finance_lab_query_all("SELECT id,label,method_type FROM billing_payment_methods WHERE active=1 ORDER BY sort_order ASC,id ASC",array());
        if ($mq['ok']) $methodRows = $mq['rows'];
    }

    $sourceRows = array();
    if (finance_lab_table_exists('billing_clients')) {
        $sq = finance_lab_query_all(
            "SELECT id,name,company_name,active FROM billing_clients ORDER BY active DESC,COALESCE(NULLIF(company_name,''),name) ASC,id ASC",
            array()
        );
        if ($sq['ok']) $sourceRows = $sq['rows'];
    }

    echo '<section class="fl-card fl-one-off-section">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">EXTRAS & BÔNUS</span><h2>Lançamentos avulsos</h2><p>Registre bônus, serviços extras e projetos sem alterar a mensalidade recorrente.</p></div><strong class="fl-count">'.count($client['one_offs']).'</strong></div>';

    $openOneOff = $oneOffError !== '' || (string)($_GET['new_one_off'] ?? '') === '1';
    echo '<details class="fl-create"'.($openOneOff?' open':'').'>';
    echo '<summary>+ Novo lançamento avulso</summary>';
    echo '<form method="post" class="fl-client-form" data-one-off-form>';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
    echo '<input type="hidden" name="action" value="finance_lab_one_off_create">';
    echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';

    echo '<div class="fl-form-grid">';
    $selectedOneOffType = (string)($oneOffOld['entry_type'] ?? 'extra_service');
    echo '<label><span>Tipo *</span><select name="entry_type" required>';
    foreach ($oneOffTypes as $typeValue=>$typeLabel) {
        echo '<option value="'.finance_lab_e($typeValue).'"'.($selectedOneOffType===$typeValue?' selected':'').'>'.finance_lab_e($typeLabel).'</option>';
    }
    echo '</select></label>';
    echo '<label><span>Empresa de origem</span><select name="source_client_id"><option value="">Sem empresa / outra origem</option>';
    $selectedSource=(string)($oneOffOld['source_client_id'] ?? $client['id']);
    foreach ($sourceRows as $sourceRow) {
        $sid=(int)$sourceRow['id'];
        $sourceName=trim((string)($sourceRow['company_name'] ?? ''));
        if ($sourceName==='') $sourceName=(string)($sourceRow['name'] ?? ('Cliente #'.$sid));
        if ((int)($sourceRow['active'] ?? 0)!==1) $sourceName.=' · inativo';
        echo '<option value="'.$sid.'"'.($selectedSource===(string)$sid?' selected':'').'>'.finance_lab_e($sourceName).'</option>';
    }
    echo '</select></label>';
    echo '<label><span>Título *</span><input name="title" required maxlength="190" value="'.finance_lab_e($oneOffOld['title'] ?? '').'" placeholder="Ex.: Configuração adicional Google Ads"></label>';
    echo '<label><span>Valor *</span><input name="amount" required inputmode="decimal" value="'.finance_lab_e($oneOffOld['amount'] ?? '').'" placeholder="0,00"></label>';
    echo '<label><span>Competência *</span><input type="month" name="competence_month" required value="'.finance_lab_e($oneOffOld['competence_month'] ?? date('Y-m')).'"></label>';
    echo '<label><span>Vencimento *</span><input type="date" name="due_date" required value="'.finance_lab_e($oneOffOld['due_date'] ?? date('Y-m-d')).'"></label>';
    echo '</div>';

    echo '<label class="fl-full"><span>Descrição</span><textarea name="description" rows="3" placeholder="Detalhe o bônus, serviço extra ou projeto.">'.finance_lab_e($oneOffOld['description'] ?? '').'</textarea></label>';

    $receivedNow = (string)($oneOffOld['received_now'] ?? '0') === '1';
    echo '<label class="fl-one-off-toggle"><input type="checkbox" name="received_now" value="1" data-one-off-received-toggle'.($receivedNow?' checked':'').'><span>Este valor já foi recebido</span></label>';
    echo '<div class="fl-one-off-received" data-one-off-received-fields'.($receivedNow?'':' hidden').'>';
    echo '<div class="fl-form-grid">';
    echo '<label><span>Forma de pagamento</span><select name="payment_method_id">';
    echo '<option value="">Selecione</option>';
    foreach ($methodRows as $methodRow) {
        $mid=(int)$methodRow['id'];
        echo '<option value="'.$mid.'"'.((string)($oneOffOld['payment_method_id'] ?? '')===(string)$mid?' selected':'').'>'.finance_lab_e($methodRow['label'] ?? 'Pagamento').'</option>';
    }
    echo '</select></label>';
    echo '<label><span>Data do recebimento</span><input type="date" name="paid_on" value="'.finance_lab_e($oneOffOld['paid_on'] ?? date('Y-m-d')).'"></label>';
    echo '</div>';
    if (!$methodRows) echo '<div class="fl-errors"><p>Cadastre uma forma de pagamento ativa antes de registrar como recebido.</p></div>';
    echo '</div>';

    echo '<div class="fl-form-actions"><button type="submit">Salvar lançamento</button><small>O valor entra em Extras/Bônus e não altera o contrato recorrente.</small></div>';
    echo '</form></details>';

    echo '<div class="fl-one-off-list">';
    if (!$client['one_offs']) echo '<div class="fl-empty">Nenhum lançamento avulso registrado para este cliente.</div>';
    foreach ($client['one_offs'] as $oneOff) {
        $total = (float)($oneOff['amount'] ?? 0);
        $paid = (float)($oneOff['paid_amount'] ?? 0);
        $remaining = max(0.0,$total-$paid);
        $status = (string)($oneOff['status'] ?? 'open');
        $statusLabel = $status==='paid' ? 'Recebido' : ($status==='partial' ? 'Parcial' : ($status==='cancelled' ? 'Cancelado' : 'A receber'));
        $statusClass = $status==='paid' ? 'paid' : ($status==='partial' ? 'partial' : ($status==='cancelled' ? 'cancelled' : 'open'));
        $typeLabel = $oneOffTypes[(string)($oneOff['entry_type'] ?? '')] ?? (string)($oneOff['entry_type'] ?? 'Avulso');

        echo '<article class="fl-one-off-card '.$statusClass.'" id="one-off-'.(int)$oneOff['id'].'">';
        echo '<div class="fl-one-off-main"><span class="fl-kicker">'.finance_lab_e($typeLabel).' · '.finance_lab_e(!empty($oneOff['competence_date'])?date('m/Y',strtotime((string)$oneOff['competence_date'])):'').'</span><strong>'.finance_lab_e($oneOff['title'] ?? 'Lançamento').'</strong>';
        $origin=trim((string)($oneOff['source_company_name'] ?? ''));
        if ($origin==='') $origin=trim((string)($oneOff['source_client_name'] ?? ''));
        if ($origin!=='') echo '<div class="fl-one-off-origin"><span>Origem</span><strong>'.finance_lab_e($origin).'</strong></div>';
        if (!empty($oneOff['description'])) echo '<p>'.finance_lab_e($oneOff['description']).'</p>';
        $oneOffMeta='Vencimento '.finance_lab_e(!empty($oneOff['due_date'])?date('d/m/Y',strtotime((string)$oneOff['due_date'])):'—');
        if ($paid>0) $oneOffMeta.=' · Recebido '.finance_lab_money($paid);
        if ($remaining>0.001) $oneOffMeta.=' · Saldo '.finance_lab_money($remaining);
        echo '<small>'.$oneOffMeta.'</small></div>';
        echo '<div class="fl-one-off-side"><b>'.finance_lab_money($total).'</b><em class="fl-installment-status '.$statusClass.'">'.finance_lab_e($statusLabel).'</em>';
        if ($status !== 'cancelled') {
            echo '<a class="fl-one-off-edit-button" href="/admin/billing-lab.php?client='.(int)$client['id'].'&edit_one_off='.(int)$oneOff['id'].'#one-off-'.(int)$oneOff['id'].'">Editar</a>';
        }
        echo '</div>';

        if ($editingOneOff && (int)$editingOneOff['id'] === (int)$oneOff['id'] && $status !== 'cancelled') {
            echo '<div class="fl-one-off-edit">';
            echo '<div class="fl-one-off-edit-head"><strong>Editar lançamento</strong><a href="/admin/billing-lab.php?client='.(int)$client['id'].'#one-off-'.(int)$oneOff['id'].'">Cancelar</a></div>';
            echo '<form method="post" class="fl-client-form">';
            echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
            echo '<input type="hidden" name="action" value="finance_lab_one_off_update">';
            echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';
            echo '<input type="hidden" name="one_off_id" value="'.(int)$oneOff['id'].'">';
            echo '<div class="fl-form-grid">';
            echo '<label><span>Tipo *</span><select name="entry_type" required>';
            foreach ($oneOffTypes as $typeValue=>$typeName) {
                echo '<option value="'.finance_lab_e($typeValue).'"'.((string)($oneOffEditOld['entry_type'] ?? '')===$typeValue?' selected':'').'>'.finance_lab_e($typeName).'</option>';
            }
            echo '</select></label>';
            echo '<label><span>Empresa de origem</span><select name="source_client_id"><option value="">Sem empresa / outra origem</option>';
            foreach ($sourceRows as $sourceRow) {
                $sid=(int)$sourceRow['id'];
                $sourceName=trim((string)($sourceRow['company_name'] ?? ''));
                if ($sourceName==='') $sourceName=(string)($sourceRow['name'] ?? ('Cliente #'.$sid));
                if ((int)($sourceRow['active'] ?? 0)!==1) $sourceName.=' · inativo';
                echo '<option value="'.$sid.'"'.((string)($oneOffEditOld['source_client_id'] ?? '')===(string)$sid?' selected':'').'>'.finance_lab_e($sourceName).'</option>';
            }
            echo '</select></label>';
            echo '<label><span>Título *</span><input name="title" required maxlength="190" value="'.finance_lab_e($oneOffEditOld['title'] ?? '').'"></label>';
            echo '<label><span>Valor *</span><input name="amount" required inputmode="decimal" value="'.finance_lab_e($oneOffEditOld['amount'] ?? '').'"></label>';
            echo '<label><span>Competência *</span><input type="month" name="competence_month" required value="'.finance_lab_e($oneOffEditOld['competence_month'] ?? '').'"></label>';
            echo '<label><span>Vencimento *</span><input type="date" name="due_date" required value="'.finance_lab_e($oneOffEditOld['due_date'] ?? '').'"></label>';
            echo '</div>';
            echo '<label class="fl-full"><span>Descrição</span><textarea name="description" rows="3">'.finance_lab_e($oneOffEditOld['description'] ?? '').'</textarea></label>';
            if ($paid > 0) echo '<div class="fl-one-off-edit-note">Já recebido: <strong>'.finance_lab_money($paid).'</strong>. O novo valor não pode ficar abaixo desse total.</div>';
            echo '<div class="fl-form-actions"><button type="submit">Salvar alterações</button><small>Pagamentos existentes permanecem no histórico.</small></div>';
            echo '</form></div>';
        }

        if ($status !== 'cancelled' && !empty($oneOff['charge_id'])) {
            $oneOffStatements=is_array($oneOff['statement_documents'] ?? null)?$oneOff['statement_documents']:array();
            echo '<div class="fl-doc-actions">';
            echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_document_statement_create"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="charge_id" value="'.(int)$oneOff['charge_id'].'"><button type="submit">Gerar demonstrativo PDF</button></form>';
            if ($oneOffStatements) {
                $latestOneOffStatement=$oneOffStatements[0];
                echo '<a target="_blank" rel="noopener" href="/admin/billing-document.php?id='.(int)$latestOneOffStatement['id'].'">Abrir '.finance_lab_e($latestOneOffStatement['document_number'] ?? 'PDF').'</a>';
            }
            echo '</div>';
        }

        if ($remaining > 0 && $status !== 'cancelled') {
            echo '<details class="fl-one-off-receive"><summary>Registrar recebimento</summary>';
            if ($methodRows) {
                echo '<form method="post" class="fl-one-off-receive-form">';
                echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_one_off_receive"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="one_off_id" value="'.(int)$oneOff['id'].'">';
                echo '<label><span>Valor recebido</span><input name="amount_received" required inputmode="decimal" value="'.finance_lab_e(number_format($remaining,2,',','.')).'"></label>';
                echo '<label><span>Forma</span><select name="payment_method_id" required><option value="">Selecione</option>';
                foreach ($methodRows as $methodRow) echo '<option value="'.(int)$methodRow['id'].'">'.finance_lab_e($methodRow['label'] ?? 'Pagamento').'</option>';
                echo '</select></label>';
                echo '<label><span>Data</span><input type="date" name="paid_on" required value="'.date('Y-m-d').'"></label>';
                echo '<label><span>Observação</span><input name="notes" maxlength="500" placeholder="Opcional"></label>';
                echo '<button type="submit">Registrar</button></form>';
            } else {
                echo '<div class="fl-empty">Cadastre uma forma de pagamento ativa para registrar o recebimento.</div>';
            }
            echo '</details>';
        }
        echo '</article>';
    }
    echo '</div></section>';

    echo '<div class="fl-two">';
    echo '<section class="fl-card"><div class="fl-card-head"><div><span class="fl-kicker">COBRANÇAS</span><h2>Competências & parcelas</h2><p>Gere a mensalidade do contrato com um ou mais vencimentos.</p></div></div>';

    if ($chargeError !== '') {
        echo '<div class="fl-errors"><p>'.finance_lab_e($chargeError).'</p></div>';
    }

    $activeContracts = array();
    foreach ($client['contracts'] as $contractOption) {
        if ((string)($contractOption['status'] ?? '') === 'active') $activeContracts[] = $contractOption;
    }

    if ($activeContracts) {
        $selectedContractId = (int)($chargeOld['contract_id'] ?? $activeContracts[0]['id']);
        $selectedCompetence = (string)($chargeOld['competence_month'] ?? date('Y-m'));
        $oldAmounts = is_array($chargeOld['installment_amount'] ?? null) ? array_values($chargeOld['installment_amount']) : array();
        $oldDues = is_array($chargeOld['installment_due'] ?? null) ? array_values($chargeOld['installment_due']) : array();

        echo '<details class="fl-create"'.($chargeError !== '' || (string)($_GET['new_charge'] ?? '') === '1' || !$client['competencies'] ? ' open' : '').'>';
        echo '<summary>+ Gerar cobrança mensal</summary>';
        echo '<form method="post" class="fl-charge-form" data-finance-charge-form>';
        echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
        echo '<input type="hidden" name="action" value="finance_lab_competency_create">';
        echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';
        echo '<div class="fl-form-grid">';
        echo '<label><span>Contrato *</span><select name="contract_id" required data-finance-charge-contract>';
        foreach ($activeContracts as $contractOption) {
            $cid = (int)$contractOption['id'];
            $amount = (float)($contractOption['monthly_amount'] ?? 0);
            $day = (int)($contractOption['billing_day'] ?? 0);
            echo '<option value="'.$cid.'" data-amount="'.finance_lab_e(number_format($amount,2,'.','')).'" data-billing-day="'.$day.'"'.($selectedContractId===$cid?' selected':'').'>'.finance_lab_e($contractOption['title'] ?? ('Contrato #'.$cid)).' · '.finance_lab_money($amount).'</option>';
        }
        echo '</select></label>';
        echo '<label><span>Competência *</span><input type="month" name="competence_month" value="'.finance_lab_e($selectedCompetence).'" required data-finance-competence></label>';
        echo '</div>';

        echo '<div class="fl-installment-head"><div><span class="fl-field-title">Parcelas / vencimentos</span><small>A soma precisa bater com o valor mensal do contrato.</small></div><button type="button" class="fl-small-button" data-add-installment>+ Adicionar parcela</button></div>';
        echo '<div class="fl-installments" data-installments>';

        if ($oldAmounts && count($oldAmounts) === count($oldDues)) {
            foreach ($oldAmounts as $idx=>$oldAmount) {
                echo '<div class="fl-installment-row" data-installment-row><span class="fl-installment-number">Parcela '.($idx+1).'</span><label><span>Valor</span><input name="installment_amount[]" inputmode="decimal" required value="'.finance_lab_e((string)$oldAmount).'" data-installment-amount></label><label><span>Vencimento</span><input type="date" name="installment_due[]" required value="'.finance_lab_e((string)$oldDues[$idx]).'" data-installment-due></label><button type="button" class="fl-remove-installment" data-remove-installment aria-label="Remover parcela">×</button></div>';
            }
        } else {
            echo '<div class="fl-installment-row" data-installment-row><span class="fl-installment-number">Parcela 1</span><label><span>Valor</span><input name="installment_amount[]" inputmode="decimal" required data-installment-amount></label><label><span>Vencimento</span><input type="date" name="installment_due[]" required data-installment-due></label><button type="button" class="fl-remove-installment" data-remove-installment aria-label="Remover parcela">×</button></div>';
        }

        echo '</div>';
        echo '<div class="fl-charge-total"><span>Previsto: <strong data-charge-expected>R$ 0,00</strong></span><span>Parcelado: <strong data-charge-sum>R$ 0,00</strong></span><span data-charge-balance>Falta R$ 0,00</span></div>';
        echo '<div class="fl-form-actions"><button type="submit">Salvar cobranca</button><small>A competencia e as parcelas serao criadas. Depois voce pode registrar pagamentos manuais ou receber comprovantes pelo portal.</small></div>';
        echo '</form></details>';
    } else {
        echo '<div class="fl-empty">Cadastre e ative um contrato antes de gerar cobrancas.</div>';
    }

    echo '<div class="fl-competency-list">';
    if (!$client['competencies']) {
        echo '<div class="fl-empty">Nenhuma competencia gerada ainda.</div>';
    }
    foreach ($client['competencies'] as $competency) {
        $installments = is_array($competency['installments'] ?? null) ? $competency['installments'] : array();
        $monthLabel = !empty($competency['competence_date']) ? date('m/Y',strtotime((string)$competency['competence_date'])) : '';
        echo '<article class="fl-competency">';
        echo '<div class="fl-competency-head"><div><span class="fl-kicker">COMPETENCIA '.finance_lab_e($monthLabel).'</span><strong>'.finance_lab_e($competency['contract_title'] ?? 'Contrato').'</strong></div><div class="fl-competency-actions"><b>'.finance_lab_money($competency['expected_amount'] ?? 0).'</b><form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_share_create"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="competency_id" value="'.(int)$competency['id'].'"><button type="submit" class="fl-edit-link">Gerar link para cliente</button></form></div></div>';

        if ($shareReady && (int)($shareReady['client_id'] ?? 0)===(int)$client['id'] && (int)($shareReady['competency_id'] ?? 0)===(int)$competency['id']) {
            $shareUrl = (string)($shareReady['url'] ?? '');
            $competenceLabel = !empty($shareReady['competence']) ? date('m/Y',strtotime((string)$shareReady['competence'])) : $monthLabel;
            $message = 'Olá! Segue sua cobrança Cotativa referente a '.$competenceLabel.', no valor de '.finance_lab_money((float)($shareReady['amount'] ?? 0)).'. Você pode consultar os vencimentos e escolher a forma de pagamento neste link: '.$shareUrl;
            $phone = preg_replace('/\D+/','',(string)($shareReady['whatsapp'] ?? ''));
            $email = trim((string)($shareReady['email'] ?? ''));
            echo '<div class="fl-share-ready"><div><span class="fl-kicker">LINK SEGURO PRONTO</span><strong>Enviar cobrança ao cliente</strong><small>Válido até '.finance_lab_e(date('d/m/Y H:i',strtotime((string)$shareReady['expires_at']))).'.</small></div>';
            echo '<div class="fl-share-url"><input readonly value="'.finance_lab_e($shareUrl).'" data-share-url><button type="button" data-copy-share>Copiar link</button></div>';
            echo '<div class="fl-share-actions">';
            if ($phone !== '') echo '<a target="_blank" rel="noopener" href="https://wa.me/'.finance_lab_e($phone).'?text='.rawurlencode($message).'">WhatsApp</a>';
            if ($email !== '') echo '<a href="mailto:'.finance_lab_e($email).'?subject='.rawurlencode('Cobrança Cotativa · '.$competenceLabel).'&body='.rawurlencode($message).'">E-mail</a>';
            echo '<a target="_blank" rel="noopener" href="'.finance_lab_e($shareUrl).'">Visualizar como cliente</a>';
            echo '</div></div>';
        }

        echo '<div class="fl-installment-list">';
        foreach ($installments as $charge) {
            $status = (string)($charge['status'] ?? 'open');
            $statusLabel = 'Em aberto';
            $statusClass = 'open';
            if ($status === 'paid') {
                $statusLabel = 'Paga';
                $statusClass = 'paid';
            } elseif ($status === 'partial') {
                $statusLabel = 'Parcial';
                $statusClass = 'partial';
            } elseif ($status === 'cancelled') {
                $statusLabel = 'Cancelada';
                $statusClass = 'cancelled';
            } elseif (!empty($charge['due_date']) && (string)$charge['due_date'] < date('Y-m-d')) {
                $statusLabel = 'Vencida';
                $statusClass = 'overdue';
            } elseif (!empty($charge['due_date']) && (string)$charge['due_date'] === date('Y-m-d')) {
                $statusLabel = 'Vence hoje';
                $statusClass = 'today';
            }
            $paidAmount = (float)($charge['paid_amount'] ?? 0);
            $remainingAmount = max(0.0,(float)($charge['amount'] ?? 0)-$paidAmount);
            $chargeMeta='Vencimento '.finance_lab_e(!empty($charge['due_date'])?date('d/m/Y',strtotime((string)$charge['due_date'])):'—');
            if ($paidAmount>0) $chargeMeta.=' · Recebido '.finance_lab_money($paidAmount);
            if ($remainingAmount>0.001) $chargeMeta.=' · Saldo '.finance_lab_money($remainingAmount);
            echo '<div class="fl-installment-item" id="charge-'.(int)$charge['id'].'"><span><strong>Parcela '.(int)($charge['installment_number'] ?? 0).'/'.(int)($charge['installment_count'] ?? count($installments)).'</strong><small>'.$chargeMeta.'</small></span><b>'.finance_lab_money($charge['amount'] ?? 0).'</b><em class="fl-installment-status '.$statusClass.'">'.finance_lab_e($statusLabel).'</em></div>';

            if ($status !== 'cancelled') {
                $statementDocs=is_array($charge['statement_documents'] ?? null)?$charge['statement_documents']:array();
                echo '<div class="fl-doc-actions">';
                echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_document_statement_create"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="charge_id" value="'.(int)$charge['id'].'"><button type="submit">Gerar demonstrativo PDF</button></form>';
                if ($statementDocs) {
                    $latestStatement=$statementDocs[0];
                    echo '<a target="_blank" rel="noopener" href="/admin/billing-document.php?id='.(int)$latestStatement['id'].'">Abrir '.finance_lab_e($latestStatement['document_number'] ?? 'PDF').'</a>';
                }
                echo '</div>';
            }

            if ($remainingAmount > 0 && $status !== 'cancelled') {
                echo '<details class="fl-manual-payment">';
                echo '<summary>Registrar pagamento manual</summary>';
                if ($methodRows) {
                    echo '<form method="post" enctype="multipart/form-data" class="fl-manual-payment-form">';
                    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
                    echo '<input type="hidden" name="action" value="finance_lab_manual_payment_create">';
                    echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';
                    echo '<input type="hidden" name="charge_id" value="'.(int)$charge['id'].'">';
                    echo '<label><span>Valor recebido</span><input name="amount_received" required inputmode="decimal" value="'.finance_lab_e(number_format($remainingAmount,2,',','.')).'"></label>';
                    echo '<label><span>Data real do pagamento</span><input type="date" name="paid_on" required max="'.date('Y-m-d').'" value="'.date('Y-m-d').'"></label>';
                    echo '<label><span>Forma de pagamento</span><select name="payment_method_id" required><option value="">Selecione</option>';
                    foreach ($methodRows as $methodRow) {
                        echo '<option value="'.(int)$methodRow['id'].'">'.finance_lab_e($methodRow['label'] ?? 'Pagamento').'</option>';
                    }
                    echo '</select></label>';
                    echo '<label class="fl-manual-note"><span>Observação</span><input name="notes" maxlength="500" placeholder="Ex.: pagamento referente a setembro"></label>';
                    echo '<label class="fl-manual-proof"><span>Comprovante de pagamento <em>(opcional)</em></span><input type="file" name="payment_proof" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"><small>PDF, JPG ou PNG · ate 8 MB. O arquivo fica vinculado a este pagamento.</small></label>';
                    echo '<button type="submit">Registrar pagamento</button>';
                    echo '</form>';
                    echo '<small class="fl-manual-hint">Use a data em que o dinheiro realmente entrou. Pagamentos parciais sao permitidos e o comprovante e opcional.</small>';
                } else {
                    echo '<div class="fl-empty">Cadastre uma forma de pagamento ativa antes de registrar manualmente.</div>';
                }
                echo '</details>';
            }

            $proofs = is_array($charge['proofs'] ?? null) ? $charge['proofs'] : array();
            foreach ($proofs as $proof) {
                $proofStatus = (string)($proof['status'] ?? 'pending');
                $proofLabel = $proofStatus === 'approved' ? 'Confirmado' : ($proofStatus === 'rejected' ? 'Rejeitado' : 'Aguardando conferencia');
                echo '<div class="fl-proof-card '.$proofStatus.'" id="proof-'.(int)$proof['id'].'">';
                echo '<div><span class="fl-kicker">COMPROVANTE #'.(int)$proof['id'].'</span><strong>'.finance_lab_e($proof['original_name'] ?? 'Comprovante').'</strong><small>'.finance_lab_money($proof['declared_amount'] ?? 0).' · '.finance_lab_e($proof['payment_method_label'] ?? '').' · '.finance_lab_e(!empty($proof['uploaded_at'])?date('d/m/Y H:i',strtotime((string)$proof['uploaded_at'])):'').'</small></div>';
                echo '<div class="fl-proof-actions"><span class="fl-proof-status '.$proofStatus.'">'.finance_lab_e($proofLabel).'</span><a class="fl-edit-link" target="_blank" rel="noopener" href="/admin/billing-proof.php?id='.(int)$proof['id'].'">Abrir comprovante</a></div>';

                if ($proofStatus === 'pending') {
                    echo '<div class="fl-proof-review">';
                    echo '<form method="post" class="fl-proof-confirm-form">';
                    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_payment_confirm"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="proof_id" value="'.(int)$proof['id'].'">';
                    echo '<label><span>Valor recebido</span><input name="amount_received" required inputmode="decimal" value="'.finance_lab_e(number_format((float)$proof['declared_amount'],2,',','.')).'"></label>';
                    echo '<label><span>Data</span><input type="date" name="paid_on" required value="'.date('Y-m-d').'"></label>';
                    echo '<label class="fl-proof-notes"><span>Observação</span><input name="notes" maxlength="500" placeholder="Opcional"></label>';
                    echo '<button type="submit">Confirmar pagamento</button></form>';

                    echo '<form method="post" class="fl-proof-reject-form"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_proof_reject"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="proof_id" value="'.(int)$proof['id'].'"><input name="notes" maxlength="500" placeholder="Motivo opcional"><button type="submit">Rejeitar comprovante</button></form>';
                    echo '</div>';
                } elseif (!empty($proof['review_notes'])) {
                    echo '<div class="fl-proof-note">'.finance_lab_e($proof['review_notes']).'</div>';
                }
                echo '</div>';
            }
        }
        echo '</div></article>';
    }
    echo '</div></section>';

    echo '<section class="fl-card"><div class="fl-card-head"><div><span class="fl-kicker">CONTRATOS</span><h2>Servicos</h2><p>Monte um contrato com um ou varios servicos recorrentes para este cliente.</p></div></div>';

    $isEditing = $editingContract !== null;
    $openContractForm = $isEditing || $contractError !== '' || (string)($_GET['new_contract'] ?? '') === '1' || !$client['contracts'];
    echo '<details class="fl-create"'.($openContractForm ? ' open' : '').'>';
    echo '<summary>'.($isEditing ? 'Editar contrato #'.(int)$editingContract['id'] : '+ Novo contrato').'</summary>';
    echo '<form method="post" class="fl-client-form">';
    echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
    echo '<input type="hidden" name="action" value="'.($isEditing ? 'finance_lab_contract_update' : 'finance_lab_contract_create').'">';
    echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';
    if ($isEditing) {
        echo '<input type="hidden" name="contract_id" value="'.(int)$editingContract['id'].'">';
    }
    $selectedServices = is_array($contractOld['services'] ?? null) ? $contractOld['services'] : array();

    echo '<div class="fl-service-picker"><span class="fl-field-title">Servicos contratados *</span><div class="fl-service-grid">';
    foreach ($serviceCatalog as $service) {
        $checked = in_array($service,$selectedServices,true) ? ' checked' : '';
        echo '<label class="fl-service-option"><input type="checkbox" name="services[]" value="'.finance_lab_e($service).'"'.$checked.'><span>'.finance_lab_e($service).'</span></label>';
    }
    echo '</div></div>';

    echo '<div class="fl-form-grid">';
    echo '<label><span>Servico personalizado</span><input name="custom_service" maxlength="190" value="'.finance_lab_e($contractOld['custom_service'] ?? '').'" placeholder="Use se marcar Outro/Personalizado"></label>';
    echo '<label><span>Valor mensal total *</span><input name="monthly_amount" required inputmode="decimal" value="'.finance_lab_e($contractOld['monthly_amount'] ?? '').'" placeholder="1.500,00"></label>';
    echo '<label><span>Dia de cobranca</span><input type="number" name="billing_day" min="1" max="31" value="'.finance_lab_e($contractOld['billing_day'] ?? '').'" placeholder="5"></label>';
    echo '<label><span>Inicio</span><input type="date" name="starts_on" value="'.finance_lab_e($contractOld['starts_on'] ?? date('Y-m-d')).'"></label>';
    if ($isEditing) {
        $statusValue = (string)($contractOld['status'] ?? 'active');
        echo '<label><span>Status</span><select name="status"><option value="active"'.($statusValue==='active'?' selected':'').'>Ativo</option><option value="inactive"'.($statusValue==='inactive'?' selected':'').'>Inativo</option></select></label>';
    }
    echo '</div>';
    echo '<div class="fl-ai-field">';
    echo '<div class="fl-ai-field-head"><span class="fl-field-title">Descricao / escopo</span><button type="button" class="fl-ai-button" data-finance-ai-description>✨ Gerar descricao com IA</button></div>';
    echo '<textarea name="description" rows="5" data-finance-description>'.finance_lab_e($contractOld['description'] ?? '').'</textarea>';
    echo '<div class="fl-ai-status" data-finance-ai-status aria-live="polite"></div>';
    echo '</div>';
    echo '<div class="fl-form-actions"><button type="submit">'.($isEditing?'Salvar alteracoes':'Salvar contrato').'</button>';
    if ($isEditing) {
        echo '<a class="fl-cancel-edit" href="/admin/billing-lab.php?client='.(int)$client['id'].'">Cancelar edicao</a>';
    }
    echo '<small>'.($isEditing?'O contrato existente sera atualizado e auditado.':'Somente contrato e vinculos de servicos serao alterados.').'</small></div>';
    echo '</form></details>';

    echo '<div class="fl-list">';
    if (!$client['contracts']) { echo '<div class="fl-empty">Nenhum contrato encontrado.</div>'; }
    foreach ($client['contracts'] as $contract) {
        $meta = array();
        if (!empty($contract['status'])) $meta[] = (string)$contract['status'];
        if (!empty($contract['billing_day'])) $meta[] = 'cobranca dia '.(int)$contract['billing_day'];
        if ((string)($contract['status'] ?? '') === 'active' && (int)($contract['billing_day'] ?? 0) > 0) $meta[] = 'mensalidade automatica';
        if (!empty($contract['starts_on'])) $meta[] = 'inicio '.date('d/m/Y',strtotime((string)$contract['starts_on']));
        $contractServices = is_array($contract['services'] ?? null) ? $contract['services'] : array();
        if (!$contractServices && !empty($contract['title'])) $contractServices = array((string)$contract['title']);
        echo '<div class="fl-contract-row"><div class="fl-contract-main"><strong>'.finance_lab_e($contract['title'] ?? 'Contrato').'</strong><small>'.finance_lab_e(implode(' · ',$meta)).'</small><div class="fl-service-tags">';
        foreach ($contractServices as $serviceName) echo '<span>'.finance_lab_e($serviceName).'</span>';
        echo '</div></div><div class="fl-contract-side"><b>'.finance_lab_money($contract['monthly_amount'] ?? 0).'</b><a class="fl-edit-link" href="/admin/billing-lab.php?client='.(int)$client['id'].'&edit_contract='.(int)$contract['id'].'">Editar</a></div></div>';
    }
    echo '</div></section>';
    echo '</div>';

    echo '<section class="fl-card fl-payments-section">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">PAGAMENTOS & RECIBOS</span><h2>Recebimentos registrados</h2><p>Cada recebimento pode gerar um recibo PDF numerado e permanente.</p></div><strong class="fl-count">'.count($client['payments']).'</strong></div>';
    echo '<div class="fl-payment-ledger">';
    if (!$client['payments']) {
        echo '<div class="fl-empty">Nenhum pagamento registrado para este cliente.</div>';
    }
    foreach ($client['payments'] as $payment) {
        $origin=trim((string)($payment['one_off_title'] ?? ''));
        if ($origin==='') $origin=trim((string)($payment['contract_title'] ?? ''));
        if ($origin==='') $origin=trim((string)($payment['description'] ?? 'Pagamento Cotativa'));
        $competence=!empty($payment['competence_date'])?date('m/Y',strtotime((string)$payment['competence_date'])):'';
        $receipt=is_array($payment['receipt_document'] ?? null)?$payment['receipt_document']:null;

        echo '<article class="fl-payment-row">';
        echo '<div><span class="fl-kicker">'.finance_lab_e(!empty($payment['paid_at'])?date('d/m/Y',strtotime((string)$payment['paid_at'])):'PAGAMENTO').'</span><strong>'.finance_lab_e($origin).'</strong><small>'.finance_lab_e($payment['method'] ?? 'Forma nao informada').($competence!==''?' · competencia '.finance_lab_e($competence):'').'</small></div>';
        echo '<b>'.finance_lab_money($payment['amount'] ?? 0).'</b>';
        echo '<div class="fl-doc-actions">';
        if ($receipt) {
            echo '<a target="_blank" rel="noopener" href="/admin/billing-document.php?id='.(int)$receipt['id'].'">Abrir '.finance_lab_e($receipt['document_number'] ?? 'recibo').'</a>';
            echo '<a href="/admin/billing-document.php?id='.(int)$receipt['id'].'&download=1">Baixar PDF</a>';
        } else {
            echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_document_receipt_create"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="payment_id" value="'.(int)$payment['id'].'"><button type="submit">Gerar recibo PDF</button></form>';
        }
        $mpCfg=function_exists('finance_mp_config')?finance_mp_config():array();
        $reference=trim((string)($payment['reference']??''));
        if((string)($mpCfg['mode']??'')==='test' && preg_match('/^Mercado Pago Order ORDTST[A-Z0-9]+$/',$reference)){
            echo '<form method="post" onsubmit="return confirm(\'Remover este pagamento de TESTE, invalidar o recibo e reabrir a cobranca?\');">';
            echo '<input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'">';
            echo '<input type="hidden" name="action" value="finance_lab_mp_test_payment_cleanup">';
            echo '<input type="hidden" name="client_id" value="'.(int)$client['id'].'">';
            echo '<input type="hidden" name="payment_id" value="'.(int)$payment['id'].'">';
            echo '<button type="submit">Remover pagamento TESTE</button>';
            echo '</form>';
        }
        echo '</div></article>';
    }
    echo '</div></section>';

    echo '<section class="fl-card fl-documents-section">';
    echo '<div class="fl-card-head"><div><span class="fl-kicker">DOCUMENTOS</span><h2>Histórico financeiro</h2><p>PDFs oficiais da Cotativa vinculados aos lançamentos originais.</p></div><strong class="fl-count">'.count($client['documents']).'</strong></div>';

    if ($documentShareReady && (int)($documentShareReady['client_id'] ?? 0)===(int)$client['id']) {
        $docShareUrl=(string)($documentShareReady['url'] ?? '');
        $docNumber=(string)($documentShareReady['document_number'] ?? 'Documento Cotativa');
        $docMessage='Ola! Segue o documento '.$docNumber.' da Cotativa: '.$docShareUrl;
        $docPhone=preg_replace('/\D+/','',(string)($documentShareReady['whatsapp'] ?? ''));
        $docEmail=trim((string)($documentShareReady['email'] ?? ''));
        echo '<div class="fl-share-ready"><div><span class="fl-kicker">LINK SEGURO DO DOCUMENTO</span><strong>'.finance_lab_e($docNumber).'</strong><small>Válido até '.finance_lab_e(date('d/m/Y H:i',strtotime((string)$documentShareReady['expires_at']))).'.</small></div>';
        echo '<div class="fl-share-url"><input readonly value="'.finance_lab_e($docShareUrl).'" data-share-url><button type="button" data-copy-share>Copiar link</button></div><div class="fl-share-actions">';
        if ($docPhone!=='') echo '<a target="_blank" rel="noopener" href="https://wa.me/'.finance_lab_e($docPhone).'?text='.rawurlencode($docMessage).'">WhatsApp</a>';
        if ($docEmail!=='') echo '<a href="mailto:'.finance_lab_e($docEmail).'?subject='.rawurlencode($docNumber.' · Cotativa').'&body='.rawurlencode($docMessage).'">E-mail</a>';
        echo '<a target="_blank" rel="noopener" href="'.finance_lab_e($docShareUrl).'">Visualizar como cliente</a>';
        echo '</div></div>';
    }

    echo '<div class="fl-document-list">';
    if (!$client['documents']) {
        echo '<div class="fl-empty">Nenhum documento financeiro gerado ainda.</div>';
    }
    foreach ($client['documents'] as $document) {
        if ((string)($document['status'] ?? 'active')!=='active') continue;
        $docType=(string)($document['document_type'] ?? '');
        $docLabel=$docType==='receipt'?'RECIBO DE PAGAMENTO':($docType==='billing_statement'?'NOTA DE FATURAMENTO':'DOCUMENTO');
        echo '<article class="fl-document-row"><div><span class="fl-kicker">'.finance_lab_e($docLabel).'</span><strong>'.finance_lab_e(($document['document_number'] ?? '') ?: ($document['title'] ?? 'Documento Cotativa')).'</strong><small>'.finance_lab_e(!empty($document['created_at'])?date('d/m/Y H:i',strtotime((string)$document['created_at'])):'').(!empty($document['amount'])?' · '.finance_lab_money($document['amount']):'').'</small></div>';
        echo '<div class="fl-document-actions"><a target="_blank" rel="noopener" href="/admin/billing-document.php?id='.(int)$document['id'].'">Visualizar PDF</a><a href="/admin/billing-document.php?id='.(int)$document['id'].'&download=1">Baixar PDF</a>';
        echo '<form method="post"><input type="hidden" name="csrf" value="'.finance_lab_e(adm_csrf()).'"><input type="hidden" name="action" value="finance_lab_document_share_create"><input type="hidden" name="client_id" value="'.(int)$client['id'].'"><input type="hidden" name="document_id" value="'.(int)$document['id'].'"><button type="submit">Gerar link seguro</button></form></div></article>';
    }
    echo '</div></section>';
}

function finance_lab_render()
{
    try {
        finance_lab_auto_generate_recurring(true,'finance_lab');
    } catch (Throwable $e) {
        adm_log('FINANCE_RECURRING_AUTO_RENDER_ERROR',array('error'=>$e->getMessage()));
    }

    if (function_exists('finance_comms_auto_prepare')) {
        try {
            finance_comms_auto_prepare();
        } catch (Throwable $e) {
            adm_log('FINANCE_LAB_COMMUNICATION_AUTO_PREPARE_ERROR',array('error'=>$e->getMessage()));
        }
    }

    $snapshot = finance_lab_snapshot();
    $clientId = isset($_GET['client']) ? (int)$_GET['client'] : 0;
    $period = finance_lab_period_from_request();
    $periodData = finance_lab_period_snapshot($snapshot['tables'],$period);

    echo '<header class="fl-top"><div><a href="/admin/" class="fl-brand">COTATIVA</a><span>Finance Lab v4.25.33</span></div><div><span class="fl-safe">FINANCEIRO + PORTAL</span><a href="/admin/billing-email.php" title="Fila, envios individuais e histórico do Finance Lab">✉ Central de E-mails</a><a href="/admin/billing-lab.php#finance-smtp" title="Configurar conta SMTP exclusiva">Configurar SMTP</a><a href="/admin/?page=billing">Recovery</a><a href="/admin/?page=deploy-center">Deploy Center</a></div></header>';
    echo '<main class="fl-shell">';

    if ($clientId > 0) {
        $client = finance_lab_client($clientId);
        if ($client) {
            finance_lab_render_client($client);
        } else {
            echo '<div class="fl-card fl-empty">Cliente não encontrado. <a href="/admin/billing-lab.php">Voltar</a></div>';
        }
        echo '</main>';
        return;
    }

    echo '<section class="fl-hero"><div><span class="fl-kicker">COTATIVA FINANCE LAB</span><h1>Histórico financeiro por mês, com datas reais.</h1><p>Selecione qualquer mês para comparar faturamento, recebimentos, extras, bônus, saldos e movimentos sem alterar a receita recorrente dos contratos.</p></div><div class="fl-live"><i></i> LAB ISOLADO</div></section>';

    echo '<div class="fl-dashboard-layout">';
    echo '<aside class="fl-side-nav" aria-label="Navegação do Finance Lab">';
    echo '<strong>FINANCE LAB</strong>';
    echo '<a href="#finance-calendar">Visão geral</a>';
    echo '<a href="#finance-movements">Movimentos</a>';
    echo '<a href="#finance-communications">Cobranças & e-mail</a>';
    echo '<a href="/admin/billing-email.php">Central de E-mails</a>';
    echo '<a href="#finance-smtp">Configurar e-mail financeiro</a>';
    echo '<a href="#finance-mercado-pago">Mercado Pago</a>';
    echo '<a href="#finance-payment-methods">Formas de pagamento</a>';
    echo '<a href="#finance-clients">Clientes</a>';
    echo '<a href="#finance-health">Diagnostico</a>';
    echo '</aside>';
    echo '<div class="fl-dashboard-content">';

    finance_lab_render_period_calendar($period,$periodData);
    finance_lab_render_period_metrics($period,$periodData);
    finance_lab_render_portfolio_metrics($snapshot);
    finance_lab_render_year_overview($period,$periodData);
    finance_lab_render_period_movements($periodData);

    if (function_exists('finance_comms_dashboard') && function_exists('finance_comms_render_dashboard')) {
        finance_comms_render_dashboard(finance_comms_dashboard());
    }

    if (function_exists('finance_mp_render_config')) {
        finance_mp_render_config();
    }

    if (!empty($periodData['errors'])) {
        echo '<div class="fl-errors">';
        foreach ($periodData['errors'] as $error) echo '<p>'.finance_lab_e($error).'</p>';
        echo '</div>';
    }

    finance_lab_render_status($snapshot);
    finance_lab_render_payment_methods($snapshot);
    finance_lab_render_clients($snapshot);
    echo '</div></div>';
    echo '</main>';
}
