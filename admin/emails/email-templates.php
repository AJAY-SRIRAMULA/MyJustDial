<?php
require __DIR__.'/../../includes/bootstrap.php';
require __DIR__.'/../../includes/auth.php';
require __DIR__.'/../../includes/email_templates.php';
$pageTitle='Email Templates'; $activeMenu='emails';
$url=$config['base_url'].'/admin/emails/email-templates.php';
$categories=emailTemplateCategories(); $categories[5]='Customer Service';
$id=max(0,(int)($_GET['edit']??0)); $editing=$id>0||isset($_GET['new']);
$row=['email_name'=>'','email_subject'=>'','email_body'=>'','category_id'=>3,'signature'=>0,'notemplate'=>0,'unsubscribe_link'=>1];
if($id){$q=$pdo->prepare('SELECT * FROM email_templates WHERE email_id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row){http_response_code(404);exit('Template not found.');}}
if($id && !isset($categories[$row['category_id']])) $categories[$row['category_id']]='Category '.$row['category_id'];
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['send_test'])) {
 verifyCsrf();
 try {
  $recipient=trim((string)($_POST['recipient']??''));
  if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid recipient email.');
  $q=$pdo->prepare('SELECT * FROM email_templates WHERE email_id=?');
  $q->execute([(int)$_POST['send_test']]); $test=$q->fetch(PDO::FETCH_ASSOC);
  if (!$test) throw new InvalidArgumentException('Template not found.');
  [$subject,$body]=emailTemplateRender($test,emailTemplateSample($recipient));
  require_once __DIR__.'/../../includes/mailer.php';
  if (!sendApplicationEmail($recipient,'[Test] '.$subject,$body,true)) throw new RuntimeException('SMTP delivery failed.');
  flash('success','Test email accepted by mail transport.');
 } catch(Throwable $e) { flash('error','Test email could not be sent. Check the recipient, template variables and SMTP settings.'); }
 header('Location: '.$url.'?'.http_build_query(['keyword'=>(string)($_GET['keyword']??''),'category'=>(int)($_GET['category']??0),'tab'=>(string)($_GET['tab']??'all')]),true,303);exit;
}

if($_SERVER['REQUEST_METHOD']==='POST' && $editing){
 verifyCsrf();
 try{
  $originalName=$row['email_name'];
  $name=trim((string)($_POST['email_name']??''));$subject=trim((string)($_POST['email_subject']??''));$body=(string)($_POST['email_body']??'');$category=(int)($_POST['category_id']??3);
  $row=array_replace($row,['email_name'=>$name,'email_subject'=>$subject,'email_body'=>$body,'category_id'=>$category,'signature'=>(int)($_POST['signature']??0),'notemplate'=>(int)($_POST['notemplate']??0),'unsubscribe_link'=>(int)($_POST['unsubscribe_link']??1)]);
  if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$name)||strlen($name)>255||$subject===''||strlen($subject)>255||preg_match('/[\r\n]/',$subject)||strlen($body)>500000||!isset($categories[$category]))throw new InvalidArgumentException('Enter a valid template name, subject and category.');
  if($id && $name!==$originalName) throw new InvalidArgumentException('Template system names cannot be changed after creation because workflows reference them.');
  $subject=emailTemplateNormalize($subject);$body=emailTemplateHtml(emailTemplateNormalize($body));if(trim(strip_tags($body))===''&&!str_contains($body,'<img'))throw new InvalidArgumentException('Enter email content.');
  $q=$pdo->prepare('SELECT email_id FROM email_templates WHERE email_name=? AND email_id<>?');$q->execute([$name,$id]);if($q->fetchColumn())throw new InvalidArgumentException('That template name already exists.');
  if($id){$q=$pdo->prepare('UPDATE email_templates SET email_name=?,email_subject=?,email_body=?,category_id=?,signature=?,notemplate=?,unsubscribe_link=? WHERE email_id=?');$q->execute([$name,$subject,$body,$category,(int)($row['signature']===1),(int)($row['notemplate']===1),(int)($row['unsubscribe_link']===1),$id]);}
  else{$q=$pdo->prepare('INSERT INTO email_templates (email_name,email_subject,email_body,category_id,signature,notemplate,unsubscribe_link,email_type,date_created,triggers,website,email_from,priority,content_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$name,$subject,$body,$category,(int)($row['signature']===1),(int)($row['notemplate']===1),(int)($row['unsubscribe_link']===1),'custom',date('YmdHis'),'',0,'',0,'text/html']);}
  flash('success','Email template saved.');header('Location: '.$url,true,303);exit;
 }catch(InvalidArgumentException $e){$error=$e->getMessage();}catch(Throwable $e){error_log('Email template save failed.');$error='Unable to save template. Please try again.';}
}
$keyword=trim((string)($_GET['keyword']??''));$category=(int)($_GET['category']??0);
$all=$pdo->query('SELECT * FROM email_templates ORDER BY email_name,email_id')->fetchAll(PDO::FETCH_ASSOC);
foreach($all as $item)if(!isset($categories[$item['category_id']]))$categories[$item['category_id']]='Category '.$item['category_id'];
$tab=($_GET['tab']??'all');
$rows=array_filter($all,fn($r)=>($tab==='all'||($tab==='custom')===($r['email_type']==='custom'))&&(!$category||((int)$r['category_id']===$category||($category===1&&(int)$r['category_id']===5)))&&($keyword===''||stripos($r['email_name'].' '.$r['email_subject'].' '.strip_tags($r['email_body']),$keyword)!==false));
$extraHead='<link rel="stylesheet" href="https://cdn.ckeditor.com/ckeditor5/48.5.1/ckeditor5.css"><link rel="stylesheet" href="'.e($config['base_url']).'/assets/css/email-templates.css">';
require __DIR__.'/../../includes/header.php';
?>
<div class="et-page">
<?php if(!$editing): ?>
<form class="et-filters" method="get"><input type="hidden" name="tab" value="<?=e($tab)?>"><input name="keyword" placeholder="Filter By Keyword" value="<?=e($keyword)?>"><select name="category"><option value="0">Filter By Category</option><?php foreach(emailTemplateCategories() as $k=>$v):?><option value="<?=$k?>" <?=$category===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select><button class="et-button" type="submit">Filter</button><a class="et-new et-button" href="<?=e($url)?>?new=1">New Email Template +</a></form>
<div class="et-tabs"><?php foreach(['all'=>'All Templates','premade'=>'Pre-Made Templates','custom'=>'My Saved Templates'] as $key=>$label):?><a class="et-tab <?=$tab===$key?'et-active':''?>" href="<?=e($url.'?'.http_build_query(['tab'=>$key,'keyword'=>$keyword,'category'=>$category]))?>"><?=e($label)?> (<?=count(array_filter($all,fn($r)=>$key==='all'||($key==='custom')===($r['email_type']==='custom')) )?>)</a><?php endforeach;?></div><div class="et-grid">
<?php foreach($rows as $r):?><?php try { [$previewSubject,$previewBody]=emailTemplateRender($r,emailTemplateSample('member@example.com')); } catch(Throwable $e) { $previewSubject=$r['email_subject'];$previewBody=emailTemplateHtml($r['email_body']); } ?><article class="et-card"><header><div><small><?=e($categories[$r['category_id']]??'Other')?></small><strong>ID: #<?= (int)$r['email_id']?> - <?=e($r['email_name'])?></strong></div><details><summary>Actions ▾</summary><div class="et-actions"><button type="button" data-dialog="et-preview-<?=$r['email_id']?>">Preview</button><button type="button" data-dialog="et-test-<?=$r['email_id']?>">Send Test</button><a href="<?=e($url)?>?edit=<?=(int)$r['email_id']?>">Customize</a></div></details></header><div class="et-subject"><i class="fa fa-envelope"></i> <?=e($previewSubject)?></div><iframe title="Email preview" sandbox="" loading="lazy" srcdoc="<?=e('<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\';"><style>body{font:14px Arial;color:#687d8c;padding:14px;overflow-wrap:anywhere}</style>'.$previewBody)?>"></iframe><footer><?=e($r['triggers']?:$r['email_name'])?></footer></article>
<dialog class="et-dialog et-full-preview" id="et-preview-<?=$r['email_id']?>"><div class="et-dialog-head"><strong>Subject: <?=e($previewSubject)?></strong><button type="button" data-close aria-label="Close preview">× Close</button></div><div class="et-preview-sheet"><iframe title="Full email preview" sandbox="" srcdoc="<?=e('<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\';"><style>body{font:16px/1.5 Arial;color:#444;padding:24px;margin:0;overflow-wrap:anywhere}h1,h2,h3{color:#087fce}a{color:#0867c9}</style>'.$previewBody)?>"></iframe></div><p class="et-preview-note">Preview uses sample member data. Images are blocked for privacy.</p></dialog>
<dialog class="et-dialog et-test-dialog" id="et-test-<?=$r['email_id']?>"><div class="et-dialog-head"><strong>Send Test Email</strong><button type="button" data-close aria-label="Close">×</button></div><form method="post"><input type="hidden" name="csrf_token" value="<?=e(csrfToken())?>"><input type="hidden" name="send_test" value="<?=(int)$r['email_id']?>"><p><?=e($r['email_name'])?></p><label>Recipient Email<input type="email" name="recipient" required placeholder="Enter email address"></label><p>Uses sample member data and a non-functional reset link. Sending will deliver a real email.</p><button class="et-button" type="submit">Send Test</button></form></dialog><?php endforeach;?>
<script>document.querySelectorAll('.et-card details').forEach(function(d){
    const summary=d.querySelector('summary');
    let pinned=false;
    d.addEventListener('pointerenter',function(e){
        if(e.pointerType!=='mouse')return;
        document.querySelectorAll('.et-card details[open]').forEach(function(other){if(other!==d)other.open=false;});
        d.open=true;
    });
    d.addEventListener('pointerleave',function(e){if(e.pointerType==='mouse'&&!pinned)d.open=false;});
    summary.addEventListener('click',function(e){
        e.preventDefault();
        pinned=d.open&&!pinned;
        if(!d.open)pinned=true;
        document.querySelectorAll('.et-card details[open]').forEach(function(other){if(other!==d)other.open=false;});
        d.open=pinned;
    });
    d.addEventListener('toggle',function(){if(!d.open)pinned=false;});
    d.addEventListener('keydown',function(e){if(e.key==='Escape'){d.open=false;pinned=false;summary.focus();}});
});
document.addEventListener('click',function(e){const b=e.target.closest('[data-dialog]');if(b){b.closest('details').open=false;document.getElementById(b.dataset.dialog).showModal();}const c=e.target.closest('[data-close]');if(c)c.closest('dialog').close();document.querySelectorAll('.et-card details[open]').forEach(d=>{if(!d.contains(e.target))d.open=false;});});document.querySelector('.et-filters select').addEventListener('change',function(){this.form.submit();});</script><?php if(!$rows):?><p>No email templates found. Create a new template to get started.</p><?php endif;?></div>
<?php else:?>
<a class="et-back" href="<?=e($url)?>">↶ Back</a><?php if($error):?><p class="et-error"><?=e($error)?></p><?php endif;?>
<form method="post" id="et-form" class="et-editor-layout"><input type="hidden" name="csrf_token" value="<?=e(csrfToken())?>"><div class="et-editor-main"><div class="et-subject-input"><input required maxlength="255" name="email_subject" placeholder="Enter Email Subject Line" value="<?=e(emailTemplateNormalize($row['email_subject']))?>"><button type="button" id="et-emoji" title="Insert emoji">☺</button></div><div class="et-tools"><button type="button" id="et-variable">{} Variables</button><select id="et-variable-choice" aria-label="Email variable"><?php foreach(['website_name','first_name','last_name','email','subscription_name','user_id','reset_url','post_title','post_date','post_start_date','post_expire_date','post_location','post_category','post_tags','post_author','post_price','post_org_url','post_status','post_url'] as $v):?><option value="{{<?=$v?>}}"> <?=$v?> </option><?php endforeach;?></select></div><textarea name="email_body" id="et-body" rows="25"><?=e(emailTemplateNormalize($row['email_body']))?></textarea><div class="et-count">Characters: <span id="et-count">0</span></div><p id="et-editor-error" hidden>Rich text editor unavailable. You can still edit the HTML in the text area.</p></div><aside class="et-settings"><section><button class="et-save" type="submit">Save Template</button><label>Template # Name:<input required name="email_name" <?=$id?'readonly':''?> value="<?=e($row['email_name'])?>" pattern="[a-z0-9]+(-[a-z0-9]+)*"></label><small>No Spaces. Only enter lower case letters and dashes.</small><label>Template Category:<select name="category_id"><?php foreach(emailTemplateCategories()+((int)$row['category_id']===5?[5=>'Customer Service (legacy)']:[]) as $k=>$v):?><option value="<?=$k?>" <?=(int)$row['category_id']===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></label><?php foreach(['signature'=>['Include Signature:','Add a signature at the end of this email.',[0=>'No',1=>'Yes']],'notemplate'=>['Include Default Template w/Logo:','',[0=>'Yes, Template + Logo Left',1=>'No']],'unsubscribe_link'=>['Include Unsubscribe Link:','Preference saved; unsubscribe delivery requires a configured unsubscribe workflow.',[1=>'Yes',0=>'No']]] as $k=>[$label,$help,$options]):?><label><?=e($label)?><select name="<?=$k?>"><?php foreach($options as $val=>$text):?><option value="<?=$val?>" <?=(int)$row[$k]===$val?'selected':''?>><?=e($text)?></option><?php endforeach;?></select></label><small><?=e($help)?></small><?php endforeach;?><a href="<?=e($url)?>">Cancel</a></section><section><h3>Draggable Content Blocks</h3><?php foreach(['Text with Image Right','Text with Image Left','2 Column Feature List','3 Column Feature List'] as $i=>$label):?><button type="button" draggable="true" class="et-block" data-block="<?=$i?>"><strong><?=e($label)?></strong><span class="et-block-art"><?php for($j=0;$j<($i===3?3:2);$j++):?><span class="<?=($i===0&&$j===1)||($i===1&&$j===0)?'et-image-art':'et-lines'?>"></span><?php endfor;?></span></button><?php endforeach;?></section></aside></form>
<script src="https://cdn.ckeditor.com/ckeditor5/48.5.1/ckeditor5.umd.js"></script><script>window.etLicense=<?=json_encode((string)(getenv('CKEDITOR_LICENSE_KEY') ?: "eyJhbGciOiJFUzI1NiJ9.eyJleHAiOjE3OTc0NjU1OTksImp0aSI6IjE5NGE5OWUwLTAzMzEtNGVjNy05NDNmLTk5YTk0MjJiNWZiZCIsInVzYWdlRW5kcG9pbnQiOiJodHRwczovL3Byb3h5LWV2ZW50LmNrZWRpdG9yLmNvbSIsImRpc3RyaWJ1dGlvbkNoYW5uZWwiOlsiY2xvdWQiLCJkcnVwYWwiLCJzaCJdLCJ3aGl0ZUxhYmVsIjp0cnVlLCJsaWNlbnNlVHlwZSI6InRyaWFsIiwiZmVhdHVyZXMiOlsiKiJdLCJ2YyI6IjA5ZTRjNDcyIn0.cKLhgf2qGnhqLMroorxQlB8M9rdoNeSMCRWhMZENZRsFJAftzcC-EPmPjeqQlh40S8XcaGn4qql7RxTQLbBR9Q"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;</script><script src="<?=e($config['base_url'])?>/assets/js/email-templates.js"></script>
<?php endif;?></div><?php require __DIR__.'/../../includes/footer.php';?>
