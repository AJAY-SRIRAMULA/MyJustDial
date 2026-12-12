<?php

function memberLeadSettings(PDO $pdo): array
{
    $query = $pdo->query("SELECT setting_value FROM website_design_settings
        WHERE layout_group='myjustdial_leads' AND setting_name='routing' ORDER BY setting_id DESC LIMIT 1");
    $saved = json_decode((string)$query->fetchColumn(), true);
    return (is_array($saved) ? $saved : []) + [
        'auto'=>false, 'visitor_limit'=>0, 'match_limit'=>0, 'accept_limit'=>null, 'notify_invalid'=>false,
        'rules'=>[['id'=>'main','name'=>'Main Rule','plan'=>0,'enabled'=>true,'by'=>'either']],
    ];
}

function memberLeadStatuses(): array
{
    return ['Accepted','Declined','Follow-Up','Matched','Unmatched','Bad Lead','Closed','Sold Out'];
}

function memberLeadAddMatch(PDO $pdo, int $leadId, int $memberId, string $type, string $source, string $price = '0'): void
{
    $query = $pdo->prepare("INSERT INTO lead_matches
        (lead_id,user_id,lead_matched,lead_points,lead_match_notes,lead_status,match_price,lead_token,
         lead_matched_by,lead_viewed,lead_type,lead_distance,lead_rating,lead_chosen,lead_response,lead_accepted,lead_updated)
        SELECT ?,?,?,0,'',0,?,?,?,'',?,'','',0,'','',''
        WHERE NOT EXISTS (SELECT 1 FROM lead_matches WHERE lead_id=? AND user_id=?)");
    $query->execute([$leadId,$memberId,date('YmdHis'),$price,bin2hex(random_bytes(16)),$source,$type,$leadId,$memberId]);
}

function memberLeadCandidates(PDO $pdo, array $lead, string $keyword = ''): array
{
    $location = trim(explode(',', (string)($lead['lead_location'] ?? ''), 2)[0]);
    $category = (int)($lead['top_id'] ?? 0);
    $conditions = ['u.active=2'];
    $values = [$category, $location];
    if ($keyword !== '') {
        $conditions[] = "(CONCAT_WS(' ',u.first_name,u.last_name,u.company,u.email) LIKE ? OR CAST(u.user_id AS CHAR)=?)";
        array_push($values, '%' . $keyword . '%', $keyword);
    } else {
        $conditions[] = "((?>0 AND u.profession_id=?) OR (?<>'' AND LOWER(u.city)=LOWER(?)))";
        array_push($values,$category,$category,$location,$location);
    }
    if (!$category && $location === '' && $keyword === '') return [];
    $where = implode(' AND ', $conditions);
    $query = $pdo->prepare("SELECT u.user_id,u.first_name,u.last_name,u.company,u.email,u.subscription_id,
        u.city, (u.profession_id=?) AS same_category, (LOWER(u.city)=LOWER(?)) AS same_city,
        COALESCE(s.lead_price,0) AS match_price
        FROM users_data u LEFT JOIN subscription_types s ON s.subscription_id=u.subscription_id
        WHERE $where ORDER BY (same_category + same_city) DESC, u.user_id" . ($keyword !== '' ? ' LIMIT 100' : ''));
    $query->execute($values);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function memberLeadAutoMatch(PDO $pdo, int $leadId, array $lead, array $settings): int
{
    if (!$settings['auto'] || !$settings['match_limit'] || $settings['accept_limit'] === 0) return 0;
    $rules = array_column($settings['rules'], null, 'plan');
    $matched = 0;
    $invalid = 0;
    foreach (memberLeadCandidates($pdo, $lead) as $member) {
        $rule = $rules[$member['subscription_id']] ?? $rules[0] ?? null;
        if (!$rule || !$rule['enabled']) continue;
        $category = !empty($lead['top_id']) && (bool)$member['same_category'];
        $city = $member['city'] !== '' && (bool)$member['same_city'];
        $eligible = match ($rule['by']) {
            'category' => $category, 'location' => $city, 'both' => $category && $city,
            default => $category || $city,
        };
        if (!$eligible) continue;
        if (!filter_var($member['email'], FILTER_VALIDATE_EMAIL)) {
            $invalid++;
            continue;
        }
        memberLeadAddMatch($pdo, $leadId, (int)$member['user_id'], 'automatic', 'website', (string)$member['match_price']);
        if (++$matched >= $settings['match_limit']) break;
    }
    return $invalid;
}

function memberLeadFilters(array $input): array
{
    $filters = array_intersect_key($input, array_flip(['q','from','to','status','activity','category','sort','direction','limit']));
    return array_filter($filters, static fn($value) => is_scalar($value) && (string)$value !== '');
}

function memberLeadFields(array $form): array
{
    $fields = [];
    foreach ($form['fields'] as $field) {
        $name = trim((string)$field['field_name']);
        $type = publicFormFieldType($field);
        if ((string)$field['field_input_view'] === '0' || publicFormIsCredentialField($field)
            || in_array($type,['html','submit','captcha','honeypot'],true)) continue;
        if (in_array($type,['section','help_alert'],true)) {
            $fields[] = $field;
            continue;
        }
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,79}$/D',$name) && !in_array(strtolower($name), [
            'lead_id','token','utoken','status','date_added','revision_timestamp','origin_ip','flow_source','formname','lead_more',
        ],true)) $fields[$name] = $field;
    }
    return $fields;
}

function memberLeadMeta(PDO $pdo, int $leadId, array $values): void
{
    $remove = $pdo->prepare("DELETE FROM users_meta WHERE `database`='leads' AND database_id=? AND `key`=?");
    $insert = $pdo->prepare("INSERT INTO users_meta (`database`,database_id,`key`,value,date_added) VALUES ('leads',?,?,?,?)");
    foreach ($values as $key => $value) {
        $remove->execute([$leadId,$key]);
        if ($value !== '') $insert->execute([$leadId,$key,$value,date('YmdHis')]);
    }
}

function memberLeadSettingsSave(PDO $pdo, array $settings): void
{
    $query = $pdo->query("SELECT setting_id FROM website_design_settings
        WHERE layout_group='myjustdial_leads' AND setting_name='routing' ORDER BY setting_id DESC LIMIT 1 FOR UPDATE");
    $id = $query->fetchColumn();
    $json = json_encode($settings, JSON_THROW_ON_ERROR);
    if ($id) $pdo->prepare('UPDATE website_design_settings SET setting_value=? WHERE setting_id=?')->execute([$json,$id]);
    else $pdo->prepare("INSERT INTO website_design_settings (setting_name,setting_value,layout_group) VALUES ('routing',?,'myjustdial_leads')")->execute([$json]);
}

function memberLeadAdminAction(PDO $pdo, array $input, array $leadForm, array $categories, array $plans): string
{
    $action = $input['action'] ?? '';
    if ($action === 'smart-list') {
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) throw new RuntimeException('Enter a smart list name.');
        $filters = memberLeadFilters(is_array($input['filters'] ?? null) ? $input['filters'] : []);
        $admin = (int)$_SESSION['admin_id'];
        $pdo->prepare("INSERT INTO smart_lists (smart_list_name,smart_list_query_token,smart_list_type,smart_list_modified_by,smart_list_created_by,smart_list_created,smart_list_query_params)
            VALUES (?,?,'leads',?,?,NOW(),?)")->execute([$name,'mjd:' . bin2hex(random_bytes(16)),$admin,$admin,json_encode($filters, JSON_THROW_ON_ERROR)]);
        return 'Smart list saved.';
    }
    if ($action === 'settings' || $action === 'rule') {
        $settings = memberLeadSettings($pdo);
        if ($action === 'settings') {
            foreach (['auto','notify_invalid'] as $key) $settings[$key] = isset($input[$key]);
            foreach (['visitor_limit','match_limit','accept_limit'] as $key) {
                $value = trim((string)($input[$key] ?? ''));
                if ($value !== '' && !preg_match('/^\d{1,4}$/D', $value)) throw new RuntimeException('Enter a valid limit.');
                $settings[$key] = $value === '' && $key === 'accept_limit' ? null : (int)$value;
            }
        } else {
            $id = (string)($input['rule_id'] ?? '');
            $name = trim((string)($input['rule_name'] ?? ''));
            $plan = (int)($input['plan'] ?? 0);
            $by = $input['by'] ?? '';
            if ($name === '' || mb_strlen($name) > 100 || !in_array($by, ['either','both','location','category'], true)
                || ($id !== 'main' && !isset($plans[$plan]))) throw new RuntimeException('Enter a rule name, membership plan and matching criteria.');
            if ($id === 'main') $plan = 0;
            $rules = array_column($settings['rules'], null, 'id');
            if ($id !== '' && !isset($rules[$id])) throw new RuntimeException('Rule unavailable.');
            foreach ($rules as $rule) {
                if ($rule['id'] !== $id && (int)$rule['plan'] === $plan) throw new RuntimeException('That plan already has a rule.');
            }
            $id = $id ?: bin2hex(random_bytes(8));
            $rules[$id] = ['id'=>$id,'name'=>$name,'plan'=>$plan,'enabled'=>isset($input['enabled']),'by'=>$by];
            $settings['rules'] = array_values($rules);
        }
        memberLeadSettingsSave($pdo, $settings);
        return $action === 'rule' ? 'Lead rule saved.' : 'Lead settings saved.';
    }

    $leadId = (int)($input['lead_id'] ?? 0);
    $lead = null;
    if ($action !== 'new') {
        $query = $pdo->prepare('SELECT * FROM leads WHERE lead_id=? FOR UPDATE');
        $query->execute([$leadId]);
        $lead = $query->fetch(PDO::FETCH_ASSOC);
        if (!$lead) throw new RuntimeException('Lead unavailable.');
    }
    if ($action === 'status') {
        $status = $input['status'] ?? '';
        if (!in_array($status, memberLeadStatuses(), true)) throw new RuntimeException('Choose a lead status.');
        $pdo->prepare('UPDATE leads SET status=? WHERE lead_id=?')->execute([$status,$leadId]);
        return 'Lead status updated.';
    }
    if ($action === 'match' || $action === 'accept') {
        $memberId = (int)($input['member_id'] ?? 0);
        if ($action === 'match') {
            $query = $pdo->prepare('SELECT COALESCE(s.lead_price,0) FROM users_data u
                LEFT JOIN subscription_types s ON s.subscription_id=u.subscription_id WHERE u.active=2 AND u.user_id=?');
            $query->execute([$memberId]);
            $price = $query->fetchColumn();
            if ($price === false) throw new RuntimeException('Choose an active member.');
            memberLeadAddMatch($pdo,$leadId,$memberId,'manual','administrator',(string)$price);
            return 'Member matched.';
        }
        $limit = memberLeadSettings($pdo)['accept_limit'];
        $query = $pdo->prepare("SELECT COUNT(DISTINCT user_id) FROM lead_matches WHERE lead_id=? AND lead_accepted<>''");
        $query->execute([$leadId]);
        if ($limit !== null && (int)$query->fetchColumn() >= $limit) throw new RuntimeException('This lead has reached its accepted-match limit.');
        $query = $pdo->prepare("UPDATE lead_matches SET lead_accepted=?,lead_updated=? WHERE lead_id=? AND user_id=? AND lead_accepted=''");
        $query->execute([date('YmdHis'),date('YmdHis'),$leadId,$memberId]);
        if (!$query->rowCount()) throw new RuntimeException('A pending match was not found.');
        return 'Match marked accepted.';
    }
    if ($action === 'delete') {
        if (($input['confirmed'] ?? '') !== '1') throw new RuntimeException('Confirm the lead deletion.');
        $pdo->prepare('DELETE FROM lead_matches WHERE lead_id=?')->execute([$leadId]);
        $pdo->prepare("DELETE FROM users_meta WHERE `database`='leads' AND database_id=?")->execute([$leadId]);
        $pdo->prepare('DELETE FROM leads WHERE lead_id=?')->execute([$leadId]);
        return 'Lead deleted.';
    }
    if ($action === 'clone') {
        $destination = ['leads','lead_id',array_keys($lead)];
        unset($lead['lead_id'],$lead['revision_timestamp']);
        $lead = array_replace($lead, ['token'=>bin2hex(random_bytes(16)), 'date_added'=>date('YmdHis'),'status'=>'New','origin_ip'=>'','flow_source'=>'admin','lead_more'=>0]);
        $cloneId = insertDynamicDestination($pdo,$destination,$lead);
        $pdo->prepare("INSERT INTO users_meta (`database`,database_id,`key`,value,date_added)
            SELECT 'leads',?,`key`,value,? FROM users_meta WHERE `database`='leads' AND database_id=? AND LEFT(`key`,2)<>'__'")
            ->execute([$cloneId,date('YmdHis'),$leadId]);
        return 'Lead cloned.';
    }
    if (!in_array($action,['new','edit'],true)) throw new RuntimeException('Unknown lead action.');
    $values = $meta = [];
    $configuredFields = memberLeadFields($leadForm);
    if (!$configuredFields) throw new RuntimeException('The Get Matched form is unavailable.');
    $submitted = is_array($input['fields'] ?? null) ? $input['fields'] : [];
    $leadColumns = $pdo->query("SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='leads'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $savedMeta = [];
    if ($lead) {
        $query = $pdo->prepare("SELECT `key`,value FROM users_meta WHERE `database`='leads' AND database_id=? ORDER BY meta_id");
        $query->execute([$leadId]);
        $savedMeta = $query->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    foreach ($configuredFields as $key=>$field) {
        if (!is_string($key)) continue;
        $type = publicFormFieldType($field);
        $label = $field['field_text'] ?: $key;
        $previous = (string)($lead[$key] ?? $savedMeta[$key] ?? '');
        $raw = $type === 'file' ? (configuredFormUpload('fields',$key) ?? $previous) : ($submitted[$key] ?? '');
        $options = $type === 'yes_no' ? ['Yes','No'] : publicFormFieldOptions($field);
        if ($type === 'checkbox_group') {
            if ($raw === '') $raw = [];
            if (!is_array($raw)) throw new RuntimeException('Invalid selection for ' . $label . '.');
            $selected = [];
            foreach ($raw as $option) {
                if (!is_string($option) || !in_array($option,$options,true)) throw new RuntimeException('Invalid selection for ' . $label . '.');
                $selected[] = $option;
            }
            $value = $selected ? json_encode(array_values(array_unique($selected)),JSON_THROW_ON_ERROR) : '';
        } else {
            if (!is_scalar($raw)) throw new RuntimeException('Invalid value for ' . $label . '.');
            $value = trim((string)$raw);
            if ($value !== '') {
                if (in_array($type,['select','radio','yes_no','country','state','top_category'],true)
                    && !in_array($value,$options,true) && $value !== $previous) throw new RuntimeException('Invalid selection for ' . $label . '.');
                if (($type === 'email' || $key === 'lead_email') && !filter_var($value,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.');
                if ($type === 'url' && !filter_var($value,FILTER_VALIDATE_URL)) throw new RuntimeException('Enter a valid URL for ' . $label . '.');
                if (in_array($type,['number','price','years'],true) && !is_numeric($value)) throw new RuntimeException('Enter a valid number for ' . $label . '.');
                if (in_array($type,['tel','phone_country'],true) && !validFormPhone($value) && $value !== $previous) throw new RuntimeException('Enter a valid phone number for ' . $label . '.');
            }
        }
        if ($value === '' && $field['field_required']) throw new RuntimeException('Complete ' . $label . '.');
        if ($key === 'top_id') {
            if ($value !== '' && (!ctype_digit($value) || ((int)$value !== 0 && !isset($categories[(int)$value])))) throw new RuntimeException('Choose an available category.');
            $value = (int)$value;
        }
        if ($key === 'lead_price') {
            if ($value !== '' && !preg_match('/^\d{1,4}(?:\.\d{1,2})?$/D',$value)) throw new RuntimeException('Enter a valid lead price.');
            $value = $value === '' ? '0' : $value;
        }
        if (!array_key_exists($key,$leadColumns)) {
            $meta[$key] = $value;
            continue;
        }
        if ($leadColumns[$key] !== null && mb_strlen((string)$value) > (int)$leadColumns[$key]) throw new RuntimeException($label . ' is too long.');
        $values[$key] = $value;
    }
    if ($lead) {
        if ($values) {
            $columns = implode(',',array_map(static fn($key) => "`$key`=?",array_keys($values)));
            $pdo->prepare("UPDATE leads SET $columns WHERE lead_id=?")->execute([...array_values($values),$leadId]);
        }
    } else {
        $values += ['token'=>bin2hex(random_bytes(16)),'date_added'=>date('YmdHis'),'status'=>'New',
            'formname'=>$leadForm['form_name'],'flow_source'=>'admin'];
        $leadId = insertDynamicDestination($pdo,['leads','lead_id',[]],$values);
    }
    memberLeadMeta($pdo,$leadId,$meta);
    return $lead ? 'Lead updated.' : 'Lead created.';
}
