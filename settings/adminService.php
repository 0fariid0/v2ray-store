<?php
function v2opsLocked($o){return !empty($o['admin_locked']);}
function v2opsButtons($id,$locked){
    if(v2trialOrder(v2safeOrder($id)))return [[['text'=>$locked?'🔓 رفع قفل':'🔒 قفل سرویس','callback_data'=>'ops_'.($locked?'u':'l')."_$id"]]];
    return [
        [['text'=>'➕ حجم','callback_data'=>"ops_g_$id"],['text'=>'➕ زمان','callback_data'=>"ops_d_$id"]],
        [['text'=>'♻️ تمدید دستی','callback_data'=>"ops_r_$id"],['text'=>$locked?'🔓 رفع قفل':'🔒 قفل سرویس','callback_data'=>'ops_'.($locked?'u':'l')."_$id"]]
    ];
}
function v2opsHandle(){
    global $data,$from_id,$message_id;
    if(!preg_match('/^ops_([gdrlu])_(\d{1,12})(?:_(\d{1,10}))?(?:_([a-f0-9]{24}))?$/D',(string)($data??''),$m))return;
    if(!v2hist_allowed($from_id)){alert('اجازه ندارید.',true);exit;}
    try{v2opsRun($m,(int)$from_id,$message_id);}
    catch(Throwable $e){error_log('admin config action failed: '.$e->getCode());sendMessage('نتیجه تأیید نشد. پیش از تکرار، وضعیت پنل را بررسی کنید.');}
    exit;
}
function v2opsRun($m,$actor,$mid){
    $kind=$m[1];$id=(int)$m[2];$value=(int)($m[3]??0);$nonce=$m[4]??'';
    $back=[['text'=>'↩️ جزئیات سرویس','callback_data'=>"cfgRefresh_{$id}_a_0"]];
    $guard=v2safeLock($id);
    if(!$guard){alert('سرویس در حال تغییر است.',true);return;}
    $o=v2safeOrder($id);
    if(!$o||$o['status']!=1){alert('سرویس پیدا نشد.',true);return;}
    if(in_array($kind,['g','d','r'],true) && v2trialOrder($o)){alert('اکانت تست قابل تمدید نیست.',true);return;}
    $server=v2raystore_orderServerConfig($o['server_id']);
    if(($server['type']??'')!=='sanaei_new'){alert('این ابزار مخصوص پنل جدید است.',true);return;}
    if(v2opsLocked($o)!==($kind==='u')){alert('وضعیت قفل را دوباره بررسی کنید.',true);return;}
    $choices=['g'=>[1,2,5,10,15,20,30,40,50,100],'d'=>[1,2,3,5,7,10,15,30,60,90]];
    $plans=[];
    if($kind==='r'){
        $q=eqSql('SELECT id,title,volume,days FROM server_plans WHERE server_id=? AND active=1 ORDER BY (id=?) DESC,id',$o['server_id'],$o['fileid']);
        while($p=$q->fetch_assoc())$plans[$p['id']]=$p;
    }
    $name=v2raystore_h($o['remark']);
    if((!$value && isset($choices[$kind])) || ($kind==='r' && (!$value || str_starts_with($m[3],'0')))){
        $buttons=[];
        if($kind==='r'){
            foreach($plans as $pid=>$p)$buttons[]=['text'=>$p['title'].' · '.$p['volume'].'GB / '.$p['days'].'d','callback_data'=>"ops_r_{$id}_$pid"];
        }else foreach($choices[$kind] as $n)$buttons[]=['text'=>"+$n ".($kind==='g'?'GB':'روز'),'callback_data'=>"ops_{$kind}_{$id}_$n"];
        $start=min($value, max(0,count($buttons)-1));
        $keys=array_chunk(array_slice($buttons,$start,12),2);
        $nav=[];
        if($start)$nav[]=['text'=>'قبلی','callback_data'=>"ops_r_{$id}_0".max(0,$start-12)];
        if(count($buttons)>$start+12)$nav[]=['text'=>'بعدی','callback_data'=>"ops_r_{$id}_0".($start+12)];
        if($nav)$keys[]=$nav;
        $keys[]=$back;
        alert('انتخاب مقدار');
        editText($mid,"<b>$name</b>\n".($kind==='r'?'تمدید افزایشی با حجم و زمان پلن؛ بدون تغییر اینباند و بدون برداشت از مشتری.':'مقدار افزایش را انتخاب کنید.'),v2raystore_inlineKeyboardJson($keys),'HTML');return;
    }
    if(isset($choices[$kind])&&!in_array($value,$choices[$kind],true) || $kind==='r'&&!isset($plans[$value])){alert('گزینه معتبر نیست.',true);return;}
    $gb=$kind==='g'?$value:(float)($plans[$value]['volume']??0);
    $days=$kind==='d'?$value:(int)($plans[$value]['days']??0);
    $lock=in_array($kind,['l','u'],true);
    $live=v2viewScope(fn()=>v2raystore_sanaeiNewDetailSnapshot($server,$o),8);
    if(!$live){alert('اطلاعات پنل تأیید نشد.',true);return;}
    if(!$lock && ($gb<0||$days<0||(!$gb&&!$days)||($gb&&!$live['total'])||($days&&$live['rawExpiry']<=0))){
        alert('افزایش برای سرویس نامحدود یا شروع‌نشده معتبر نیست.',true);return;
    }
    if($kind==='r' && ($gb==0 || $days==0)){
        alert('برای تمدید دستی پلن محدود با حجم و زمان مشخص انتخاب کنید.',true);return;
    }
    $title=['g'=>'افزایش حجم','d'=>'افزایش زمان','r'=>'تمدید دستی','l'=>'قفل و قطع دسترسی','u'=>'رفع قفل و فعال‌سازی'][$kind];
    $sign=hash('sha256',serialize([$kind,$value,$gb,$days,eqFingerprint($o,$server),$live['email'],$live['total'],$live['rawExpiry'],$live['rawEnabled']]));
    $label=$title.($gb?"  +$gb GB":'').($days?"  +$days day":'');
    if(!$nonce){
        $nonce=bin2hex(random_bytes(12));
        eqSql("DELETE FROM cfg_ops WHERE stage='preview' AND stamp<UNIX_TIMESTAMP()-600 LIMIT 50");
        eqSql("INSERT INTO cfg_ops VALUES(?,?,?,UNIX_TIMESTAMP(),?,'preview')",$nonce,$id,$actor,$sign);
        $keys=[[['text'=>'تأیید '.$title,'callback_data'=>"ops_{$kind}_{$id}_{$value}_$nonce",'style'=>$lock?'danger':'success']],$back];
        alert('بررسی و تأیید');
        editText($mid,"<b>$name</b>\n🆔 $id\n$label\nمانده: ".$live['leftgb']."\nبدون تراکنش مالی".($kind==='r'?"\nسرویس فعال می‌شود.":''),v2raystore_inlineKeyboardJson($keys),'HTML');return;
    }
    if(eqSql("UPDATE cfg_ops SET stage='pending' WHERE nonce=? AND actor=? AND oid=? AND stage='preview' AND details=? AND stamp>=UNIX_TIMESTAMP()-300",$nonce,$actor,$id,$sign)!==1){
        alert('این درخواست استفاده شده، منقضی شده یا سرویس تغییر کرده است.',true);return;
    }
    alert('در حال بررسی نتیجه…');
    if($lock){
        $res=v2cfg_setPower($id,$actor,$kind==='u',true);
        $ok=$res['ok'];
        if($ok)eqSql('UPDATE orders_list SET admin_locked=? WHERE id=?',(int)($kind==='l'),$id);
    }else{
        $args=['total_bytes'=>$live['total']+(int)round($gb*1073741824),'expire_ms'=>$days?max(time()*1000,$live['rawExpiry'])+$days*86400000:$live['rawExpiry'],'force_enable'=>$kind==='r','expected'=>$live];
        $res=v2safeCentralTraffic($server,$o['server_id'],$o['uuid'],0,0,$args);
        $ok=!empty($res->success)&&empty(((array)($res->obj??[]))['nodePending']);
        if($ok)eqSql('UPDATE orders_list SET expire_date=?,notif=0 WHERE id=?',v2raystore_panelExpiryToSeconds($args['expire_ms']),$id);
    }
    $details=['label'=>$label,'gb'=>$gb,'days'=>$days,'before'=>$live['total'],'expiry'=>$live['expire_date'],'after'=>$args['total_bytes']??$live['total'],'end'=>isset($args)?v2raystore_panelExpiryToSeconds($args['expire_ms']):$live['expire_date']];
    eqSql('UPDATE cfg_ops SET stage=?,details=?,stamp=UNIX_TIMESTAMP() WHERE nonce=?',$ok?'done':'review',json_encode($details),$nonce);
    editText($mid,($ok?'✅ انجام شد':'⚠️ نتیجه تأیید نشد؛ قبل از تکرار پنل را بررسی کنید.')."\n$name\n$label",v2raystore_inlineKeyboardJson([$back]),'HTML');
}

function v2contactParse($value){
    $s=trim((string)$value);
    if(preg_match('~^[1-9][0-9]{3,15}$~D',$s) && (int)$s<=4503599627370495)return $s;
    if(preg_match('~^(?:@|(?:https?://)?t\.me/)?([a-z][a-z0-9_]{3,31})/?$~iD',$s,$m))return '@'.$m[1];
    return '';
}
function v2contactTarget(){
    return v2contactParse(v2raystore_getSettingValue('RECEIPT_CONTACT',''))?:(string)$GLOBALS['admin'];
}
function v2contactUrl($v){
    return str_starts_with($v,'@')?'https://t.me/'.substr($v,1):'tg://user?id='.(int)$v;
}
function v2contactMenu(){
    global $from_id,$admin,$data,$text,$message_id,$userInfo,$buttonValues;
    if((int)$from_id!==(int)$admin || (int)$admin<=0)return;
    $cb=(string)($data??'');
    $waiting=($userInfo['step']??'')==='receiptContactInput';
    if($waiting && $cb===''){
        if(str_starts_with((string)$text,'/start') || $text===($buttonValues['cancel']??null)){setUser();return;}
        $v=v2contactParse($text);
        if(!$v){sendMessage('یوزرنیم، لینک t.me یا آیدی عددی معتبر بفرستید.',v2raystore_inlineKeyboardJson([[['text'=>'لغو','callback_data'=>'receiptContact']]]));exit;}
        if(!v2raystore_setSettingValue('RECEIPT_CONTACT',$v)){sendMessage('ذخیره نشد.');exit;}
        $cb='receiptContact';
    }
    if(!in_array($cb,['receiptContact','receiptContactEdit','receiptContactReset','receiptContactBack'],true))return;
    setUser();$msg='';$keys=[];
    if($cb==='receiptContactBack'){
        editText($message_id,'⚙️ تنظیمات ربات',v2raystore_adminMenuKeys('Settings'),'HTML');exit;
    }
    if($cb==='receiptContactEdit'){
        setUser('receiptContactInput');
        $msg='یوزرنیم با یا بدون @، لینک t.me یا آیدی عددی مدیر را بفرستید.';
        $keys[]=[['text'=>'لغو','callback_data'=>'receiptContact']];
    }else{
        if($cb==='receiptContactReset')v2raystore_setSettingValue('RECEIPT_CONTACT','');
        $target=v2contactTarget();
        $msg="👤 <b>ارتباط برای مشکل رسید</b>\nمقصد دکمه مشتری: <code>".v2raystore_h($target)."</code>\nجزئیات خطا فقط برای مدیر اصلی ارسال می‌شود.";
        $keys[]=[['text'=>'تغییر مقصد','callback_data'=>'receiptContactEdit'],['text'=>'مدیر اصلی','callback_data'=>'receiptContactReset']];
        $keys[]=[['text'=>'بازگشت','callback_data'=>'receiptContactBack']];
    }
    $markup=v2raystore_inlineKeyboardJson($keys);
    if(empty($data))sendMessage($msg,$markup,'HTML');else editText($message_id,$msg,$markup,'HTML');
    exit;
}
// Notification retries never call the order approval functions.
function v2contactDrain(){
    global $admin;
    $rows=eqSql("SELECT id FROM pays WHERE fail_due BETWEEN 1 AND UNIX_TIMESTAMP() ORDER BY fail_due LIMIT 5");
    while($row=$rows->fetch_assoc()){
        $id=(int)$row['id'];
        if(eqSql("UPDATE pays SET fail_due=UNIX_TIMESTAMP()+300 WHERE id=? AND fail_due BETWEEN 1 AND UNIX_TIMESTAMP()",$id)!==1)continue;
        $p=eqSql("SELECT user_id,state,hash_id,approval_error,auto_tries,fail_sent FROM pays WHERE id=?",$id)->fetch_assoc();
        if(!$p)continue;
        $review=$p['state']==='approval_review';
        if(!$review && ($p['state']!=='sent'||$p['auto_tries']<3)){
            eqSql("UPDATE pays SET fail_due=0 WHERE id=?",$id);continue;
        }
        $flags=(int)$p['fail_sent'];
        if(!($flags&1)){
            $title=$review?'نتیجه تأیید مشخص نیست؛ ابتدا پنل را بررسی کنید.':'سفارش پس از سه تلاش تأیید نشد.';
            $msg="⚠️ <b>$title</b>\nتلاش خودکار متوقف شد.\n🔖 کد: <code>".v2raystore_h($p['hash_id'])."</code>\n🆔 کاربر: <code>".(int)$p['user_id']."</code>\n📝 ".v2raystore_h($p['approval_error']?:'علت نامشخص');
            $r=sendMessage($msg,null,'HTML',$admin);
            if(!empty($r->ok)||($r->error_code??0)==403){$flags|=1;eqSql("UPDATE pays SET fail_sent=fail_sent|1 WHERE id=?",$id);}
        }
        if(!($flags&2)){
            $state=eqSql('SELECT state FROM pays WHERE id=?',$id)->fetch_assoc()['state']??'';
            if(!in_array($state,['approval_review','sent'],true))continue;
            $target=v2contactTarget();
            $send=static function($url)use($p){
                $keys=v2raystore_inlineKeyboardJson([[['text'=>'👤 رفتن به پی‌وی ادمین','url'=>$url,'style'=>'primary']]]);
                return sendMessage('به ادمین پیام بدید توی تایید رسید توسط ربات مشکلی هست',$keys,null,(int)$p['user_id']);
            };
            $r=$send(v2contactUrl($target));
            if(($r->error_code??0)==400 && !str_starts_with($target,'@')){
                $name=v2contactParse(v2raystore_getUsernameByUserId((int)$target));
                if(str_starts_with($name,'@'))$r=$send(v2contactUrl($name));
            }
            if(($r->error_code??0)==400 && !str_starts_with($target,'@')){
                $copy=['text'=>'کپی آیدی ادمین','copy_text'=>['text'=>(string)$target]];
                $r=sendMessage('به ادمین پیام بدید توی تایید رسید توسط ربات مشکلی هست',v2raystore_inlineKeyboardJson([[$copy]]),null,(int)$p['user_id']);
            }
            if(!empty($r->ok)||($r->error_code??0)==403){$flags|=2;eqSql("UPDATE pays SET fail_sent=fail_sent|2 WHERE id=?",$id);}
        }
        if($flags===3)eqSql("UPDATE pays SET fail_due=0 WHERE id=?",$id);
    }
}
