<?php
function emailTemplateCategories(): array {
    return [6=>'Billing',1=>'Customer Service',4=>'Lead Emails',2=>'System Emails',3=>'My Saved Templates'];
}
function emailTemplateNormalize(string $text): string {
    return preg_replace('/%%%([a-z_]+)%%%|%([a-z_]+)%/i', '{{${1}${2}}}', $text);
}
function emailTemplateSample(string $email): array {
 return ['website_name'=>'MyJustDial','logo_url'=>'','first_name'=>'Sample','last_name'=>'Member','email'=>$email,'subscription_name'=>'Sample Plan','user_id'=>'0','reset_url'=>'https://example.invalid/reset-preview','post_title'=>'Sample post','post_date'=>'2026-12-11','post_start_date'=>'2026-12-12','post_expire_date'=>'2026-12-13','post_location'=>'Sample location','post_category'=>'Sample category','post_tags'=>'Sample tags','post_author'=>'Sample Member','post_price'=>'0','post_org_url'=>'https://example.invalid','post_status'=>'Published','post_url'=>'https://example.invalid/post-preview'];
}
function emailTemplateHtml(string $html): string {
    if (!class_exists('DOMDocument')) throw new RuntimeException('PHP DOM extension is required.');
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $body = $doc->getElementsByTagName('body')->item(0);
    $tags = explode(' ', 'p div br strong b em i u s span h1 h2 h3 h4 h5 h6 ul ol li a img table thead tbody tfoot tr th td figure figcaption blockquote hr pre code sub sup');
    foreach (iterator_to_array($body->getElementsByTagName('*')) as $node) {
        if (!in_array(strtolower($node->tagName), $tags, true)) { $node->parentNode?->removeChild($node); continue; }
        foreach (iterator_to_array($node->attributes) as $attr) {
            $name = strtolower($attr->name); $value = trim($attr->value);
            $ok = in_array($name,['alt','title'],true) || (in_array($name,['width','height','colspan','rowspan'],true) && preg_match('/^\d{1,4}%?$/D',$value));
            if ($name==='href' && $node->tagName==='a') $ok = (bool)preg_match('~^(https?://|mailto:|#|%%%[a-z_]+%%%$|%[a-z_]+%$|\{\{[a-z_]+\}\}$)~i',$value) && !preg_match('/[\x00-\x20]/',$value);
            if ($name==='src' && $node->tagName==='img') $ok = (bool)preg_match('~^https?://~i',$value) && !preg_match('/[\x00-\x20]/',$value);
            if ($name==='style') {
                $styles=[]; foreach(explode(';',$value) as $part) { $pair=explode(':',$part,2); if(count($pair)!==2)continue; [$k,$v]=array_map('trim',$pair); if(in_array(strtolower($k),explode(' ','color background-color font-size font-family font-weight font-style text-decoration text-align vertical-align width max-width height padding margin border border-collapse line-height'),true) && preg_match('/^[a-z0-9 #.,%()\x22\x27-]{1,150}$/iD',$v) && !preg_match('/url|expression/i',$v)) $styles[]=$k.':'.$v; }
                $node->setAttribute('style',implode(';',$styles)); $ok=true;
            }
            if (!$ok) $node->removeAttribute($attr->name);
        }
    }
    $out=''; foreach($body->childNodes as $node) $out.=$doc->saveHTML($node); return $out;
}
function emailTemplateFind(PDO $pdo,string $name): ?array {
    if ($name==='') return null;
    $q=$pdo->prepare('SELECT * FROM email_templates WHERE email_name=? ORDER BY email_id LIMIT 1'); $q->execute([$name]); $row=$q->fetch(PDO::FETCH_ASSOC);
    return $row && strtolower($row['email_type'])!=='disabled' ? $row : null;
}
function emailTemplateReplace(string $text,array $values,bool $html=false): string {
    return preg_replace_callback('/\{\{([a-z_]+)\}\}|%%%([a-z_]+)%%%|%([a-z_]+)%/i',function($m)use($values,$html){$k=strtolower($m[1]?:($m[2]?:$m[3])); if(!array_key_exists($k,$values))throw new RuntimeException('Unknown email variable.'); return $html?htmlspecialchars((string)$values[$k],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):(string)$values[$k];},$text);
}
function emailTemplateRender(array $row,array $values): array {
    $subject=emailTemplateReplace($row['email_subject'],$values); if(preg_match('/[\r\n]/',$subject))throw new RuntimeException('Invalid subject.');
    $body=emailTemplateHtml(emailTemplateReplace($row['email_body'],$values,true));
    if ((int)$row['signature']===1) $body.='<p>'.htmlspecialchars($values['website_name']??'MyJustDial',ENT_QUOTES,'UTF-8').' Team</p>';
    if ((int)$row['notemplate']!==1) {
        $logo=$values['logo_url']??'';
        $heading=preg_match('~^https?://~i',$logo)?'<img width="160" alt="Website logo" src="'.htmlspecialchars($logo,ENT_QUOTES,'UTF-8').'">':'<h2>'.htmlspecialchars($values['website_name']??'MyJustDial',ENT_QUOTES,'UTF-8').'</h2>';
        $body='<div style="font-family:Arial;padding:20px">'.$heading.$body.'</div>';
    }
    return [$subject,$body];
}
function emailTemplateValues(PDO $pdo,int $id,array $extra=[]): array {
    $q=$pdo->prepare('SELECT first_name,last_name,email,subscription_id FROM users_data WHERE user_id=?');$q->execute([$id]);$u=$q->fetch(PDO::FETCH_ASSOC)?:[];
    $q=$pdo->prepare('SELECT subscription_name FROM subscription_types WHERE subscription_id=?');$q->execute([$u['subscription_id']??0]);
    require_once __DIR__.'/public_website.php'; $settings=getPublicWebsiteSettings($pdo);
    return array_replace(['website_name'=>$settings['site_name'],'logo_url'=>$settings['logo_url'],'first_name'=>$u['first_name']??'','last_name'=>$u['last_name']??'','email'=>$u['email']??'','subscription_name'=>(string)$q->fetchColumn(),'user_id'=>(string)$id],$extra);
}
function emailTemplateSend(PDO $pdo,string $name,int $id,array $extra=[]): bool {
    try { $row=emailTemplateFind($pdo,$name); if(!$row){error_log("Email template unavailable: ".$name);return false;} $values=emailTemplateValues($pdo,$id,$extra); [$subject,$body]=emailTemplateRender($row,$values); require_once __DIR__.'/mailer.php'; return emailTemplateDeliver($name, $values['email'], $subject, $body); } catch(Throwable $e){error_log('Email template: notification unavailable.');return false;}
}

// Delivery is deliberately separate from the committed business transaction.
function emailTemplateDeliver(string $name, string $recipient, string $subject, string $body): bool {
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) { error_log('Email notification: invalid recipient for '.$name); return false; }
    require_once __DIR__.'/mailer.php';
    $ok = sendApplicationEmail($recipient, $subject, $body, true);
    error_log('Email notification: '.$name.($ok ? ' accepted by SMTP' : ' SMTP failed'));
    return $ok;
}
function emailFormNotifications(PDO $pdo, array $form, string $recipient, array $values = [], int $memberId = 0): void {
    try {
        $extra = ['email'=>$recipient];
        foreach (['first_name','last_name'] as $key) {
            if (isset($values[$key]) && is_scalar($values[$key])) $extra[$key] = (string)$values[$key];
        }
        if (!isset($extra['first_name']) && isset($values['yourname']) && is_scalar($values['yourname'])) $extra['first_name'] = (string)$values['yourname'];
        foreach (['post_title','post_date','post_start_date','post_expire_date','post_location','post_category','post_tags','post_author','post_price','post_org_url','post_status','post_url'] as $key) {
            if (isset($values[$key]) && is_scalar($values[$key])) $extra[$key] = (string)$values[$key];
        }
        $context = emailTemplateValues($pdo, $memberId, $extra);
        $jobs = [];
        if ((int)($form['form_email_on'] ?? 0) === 1) $jobs[] = [(string)($form['email_template'] ?? ''), $recipient];
        if ((int)($form['email_admin'] ?? 0) === 1) {
            foreach (array_unique(preg_split('/[;,\s]+/', trim((string)($form['form_email_recipient'] ?? '')), -1, PREG_SPLIT_NO_EMPTY)) as $address) $jobs[] = [(string)($form['email_template_admin'] ?? ''), $address];
        }
        foreach ($jobs as [$name,$address]) {
            try {
                $row = emailTemplateFind($pdo,$name);
                if (!$row) { error_log('Email notification: missing or disabled template '.$name); continue; }
                [$subject,$body] = emailTemplateRender($row,$context);
                emailTemplateDeliver($name,$address,$subject,$body);
            } catch (Throwable $e) { error_log('Email notification: template rendering failed for '.$name); }
        }
    } catch (Throwable $e) { error_log('Email notification: form configuration unavailable'); }
}
// Event keys are application actions; template associations are stored in the database.
function emailNotifyEvent(PDO $pdo, string $event, int $memberId): void {
    try {
        $q = $pdo->prepare("SELECT email_name FROM email_templates WHERE triggers = ? AND LOWER(email_type) <> 'disabled' ORDER BY email_id");
        $q->execute([$event]);
        foreach (array_unique($q->fetchAll(PDO::FETCH_COLUMN)) as $name) emailTemplateSend($pdo,$name,$memberId);
    } catch (Throwable $e) { error_log('Email notification: event lookup failed for '.$event); }
}
