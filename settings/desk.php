<?php
function v2deskStrict(){
    return v2raystore_receiptCheckSettings()['enabled'] && v2raystore_getSettingValue('DESK_STRICT','0')==='1';
}
function v2deskRemain($s){
    if(($s['volume_source']??'')!=='panel')return 'ثبت نشده';
    if(isset($s['volume_bytes']) && (int)$s['volume_bytes']===0)return 'نامحدود';
    return isset($s['remaining_gb'])?v2hist_num($s['remaining_gb']).' گیگ':'ثبت نشده';
}
function v2deskPrice($p){
    $cash=(int)$p['price'];
    $wallet=($p['payment_method']??'')==='wallet'?0:(int)($p['wallet_used']??0);
    $total=number_format($cash+$wallet).' تومان';
    if($wallet>0)$total.="\nکارت: ".number_format($cash).' · کیف پول: '.number_format($wallet).' تومان';
    elseif(!empty($p['wallet_quote']) && ($p['payment_method']??'')!=='wallet')
        $total.="\nسهم پیشنهادی کیف پول: ".number_format($p['wallet_quote']).' تومان';
    return $total;
}
function v2deskBtn($t,$cb,$style='primary'){return ['text'=>$t,'callback_data'=>'desk_'.$cb,'style'=>$style];}
function v2deskPv($id,$name=''){
    $name=ltrim(trim((string)$name),'@');
    if(preg_match('/^[a-zA-Z][a-zA-Z0-9_]{3,31}$/D',$name))return ['text'=>'👤 پی‌وی','url'=>'https://t.me/'.$name];
    return v2raystore_userPrivateButton((int)$id,'👤 پی‌وی');
}
function v2deskShow($msg,$rows,$back='home'){
    global $message_id,$data,$from_id;
    if($back)$rows[]=[v2deskBtn('⬅️ بازگشت',$back)];
    foreach([0,1] as $fallback){
        $keys=v2raystore_inlineKeyboardJson($rows);
        $r=empty($data)?sendMessage($msg,$keys,'HTML',$from_id):editText($message_id,$msg,$keys,'HTML');
        if(($r->error_code??0)!=400 || !v2raystore_isUserPrivacyButtonError($r->description??''))break;
        foreach($rows as &$row)foreach($row as &$b){
            if(preg_match('/^tg:\/\/user\?id=(\d+)$/',$b['url']??'',$m))$b=['text'=>'کپی آیدی','copy_text'=>['text'=>$m[1]]];
        }
        unset($row,$b);
    }
}
function v2deskProblem(){
    return "(state='approval_review' OR (state='sent' AND (desk_hold>0 OR auto_tries>=3 OR COALESCE(approval_error,'')<>'')) OR (state IN ('processing','auto_processing','wallet_processing','cancel_processing') AND COALESCE(NULLIF(approval_error_date,0),request_date)<UNIX_TIMESTAMP()-300))";
}
function v2deskFailed(){
    return "((state='approved' AND (delivery_due>0 OR (delivery_due=0 AND delivery_data LIKE '%\"attempt\":%' AND delivery_data REGEXP '\"(customer|report|status)\":false'))) OR (state IN ('sent','approved','approval_review') AND receipt_due>0) OR fail_due>0 OR desk_notice>0)";
}
function v2deskNav(&$rows,$key,$page,$more){
    $nav=[];
    if($page)$nav[]=v2deskBtn('قبلی',$key.'_'.($page-1));
    if($more)$nav[]=v2deskBtn('بعدی',$key.'_'.($page+1));
    if($nav)$rows[]=$nav;
}
function v2deskHealth($page){
    global $botState;
    eqInit();
    $t=microtime(true);
    eqSql('SELECT 1');
    $msg="🩺 <b>سلامت ربات</b> · ".v2hist_date(time())."\nدیتابیس: ".round((microtime(true)-$t)*1000,1)." ms";
    $web=bot('getWebhookInfo',['_timeout'=>4]);
    if(!empty($web->ok)){
        $w=$web->result;
        $msg.="\nوبهوک: ".(empty($w->url)?'❌ ثبت نشده':'ثبت شده').' · صف: '.(int)$w->pending_update_count;
        if(!empty($w->last_error_date))$msg.="\nآخرین خطای تلگرام: ".v2hist_date($w->last_error_date);
    }else $msg.="\nتلگرام: وضعیت وبهوک دریافت نشد";
    foreach(['botState'=>'ربات','sellState'=>'فروش','agentSellState'=>'فروش نماینده','walletState'=>'کیف پول','autoApproveState'=>'تأیید خودکار','cartToCartState'=>'کارت‌به‌کارت','renewAccountState'=>'تمدید'] as $k=>$label)
        $msg.="\n".$label.': '.(isset($botState[$k])?($botState[$k]==='on'?'🟢 روشن':'خاموش'):'پیش‌فرض');
    $msg.="\nکنترل رسید: ".(!v2raystore_receiptCheckSettings()['enabled']?'خاموش':(v2deskStrict()?'مشکوک فقط دستی':'فقط هشدار'));
    $msg.="\nآخرین بکاپ ثبت‌شده: ".v2hist_date(v2raystore_reportBackupLastTimestamp());
    foreach(['PAY'=>'پردازش پرداخت','WARN'=>'هشدار انقضا'] as $k=>$label){
        $ts=(int)v2raystore_getSettingValue('DESK_'.$k.'_OK',0);
        $msg.="\n".$label.': '.(!$ts?'هنوز ثبت نشده':((time()-$ts>240?'⚠️ ':'🟢 ').v2hist_date($ts)));
    }
    foreach(['سفارش نیازمند بررسی'=>v2deskProblem(),'پیام در صف / ناموفق'=>v2deskFailed(),'در انتظار بررسی رسید'=>"state='sent'"] as $label=>$where)
        $msg.="\n".$label.': '.eqSql("SELECT COUNT(*) FROM pays WHERE $where")->fetch_row()[0];
    foreach([1=>'حذف مستقیم',2=>'سطل زباله'] as $id=>$name){
        $p=eqPolicy($id);
        $msg.="\n$name: ".($p['enabled']?'فعال · آخرین اجرا '.v2hist_date($p['tick']):'خاموش');
    }
    $msg.="\n\n<b>آخرین بررسی پنل‌ها</b>";
    $list=eqSql("SELECT s.id,i.title,h.stamp,h.failed,h.missing FROM server_config s LEFT JOIN server_info i ON i.id=s.id LEFT JOIN expiry_health h ON h.sid=s.id ORDER BY s.id LIMIT 6 OFFSET ".($page*5))->fetch_all(MYSQLI_ASSOC);
    foreach(array_slice($list,0,5) as $r)$msg.="\n".v2raystore_h($r['title']?:$r['id']).': '.(!$r['stamp']?'داده‌ای نیست':v2hist_date($r['stamp']).($r['failed']?' · خطا':' · نامشخص: '.(int)$r['missing']));
    $rows=[[v2deskBtn('🔄 تازه‌سازی','health_'.$page),v2deskBtn('📦 سفارش‌ها','errors_0')]];
    v2deskNav($rows,'health',$page,count($list)>5);
    v2deskShow($msg,$rows);
}
function v2deskDrain(){
    global $admin;
    $q=eqSql("SELECT id FROM pays WHERE receipt_due BETWEEN 1 AND UNIX_TIMESTAMP() ORDER BY receipt_due LIMIT 3");
    while($row=$q->fetch_assoc()){
        $id=(int)$row['id'];
        if(eqSql('UPDATE pays SET receipt_due=UNIX_TIMESTAMP()+900 WHERE id=? AND receipt_due BETWEEN 1 AND UNIX_TIMESTAMP()',$id)!==1)continue;
        $p=eqSql('SELECT * FROM pays WHERE id=?',$id)->fetch_assoc();
        if(!$p)continue;
        if(in_array($p['state'],['processing','auto_processing'],true))continue;
        $missing=[];
        if(in_array($p['state'],['sent','approved','approval_review'],true) && !empty($p['receipt_file_id'])){
            $allowed=v2raystore_getOrderAdminRecipients();
            $targets=json_decode($p['desk_missing']??'',true);
            $missing=is_array($targets)?array_intersect($targets,$allowed):$allowed;
            $caption=v2raystore_buildCartToCartReceiptAdminMessage($p);
            $keys=$p['state']==='sent'?v2raystore_adminReceiptKeyboardByPay($p):null;
            if(!$keys)$caption=v2deskState($p['state'])." · <code>".v2raystore_h($p['hash_id'])."</code>\n".v2deskPrice($p);
            foreach($missing as $k=>$chat){
                $r=v2raystore_sendAdminPaymentPhotoToChat($chat,$p['hash_id'],$p['receipt_file_id'],$caption,$keys,'HTML');
                if(!empty($r['ok'])){
                    unset($missing[$k]);
                    if(isset($r['result']->result->message_id))v2raystore_storeAdminPayMessage($p['hash_id'],$chat,$r['result']->result->message_id);
                }
            }
        }
        eqSql('UPDATE pays SET receipt_due=?,desk_missing=? WHERE id=? AND BINARY receipt_file_id=?',$missing?time()+900:0,json_encode(array_values($missing)),$id,$p['receipt_file_id']);
    }
    $q=eqSql("SELECT id,hash_id,user_id,state FROM pays WHERE desk_notice BETWEEN 1 AND UNIX_TIMESTAMP() ORDER BY desk_notice LIMIT 5");
    while($p=$q->fetch_assoc()){
        if(eqSql('UPDATE pays SET desk_notice=UNIX_TIMESTAMP()+600 WHERE id=? AND desk_notice BETWEEN 1 AND UNIX_TIMESTAMP()',$p['id'])!==1)continue;
        if($p['state']==='approval_review'){
            $r=sendMessage("⚠️ عملیات ناتمام است. قبل از اقدام، پنل و پرداخت را بررسی کنید.\nکد: <code>".v2raystore_h($p['hash_id'])."</code>",v2raystore_inlineKeyboardJson([[v2deskBtn('بررسی سفارش','pay_'.$p['id'])]]),'HTML',$admin);
            if(empty($r->ok))continue;
        }
        eqSql('UPDATE pays SET desk_notice=0 WHERE id=?',$p['id']);
    }
}

function v2deskList($kind,$page){
    global $from_id;
    $skip=$page*5;
    $limit=" LIMIT 6 OFFSET $skip";
    $titles=['errors'=>'⚠️ سفارش‌های مشکل‌دار','seen'=>'📂 بررسی‌شده‌ها','queue'=>'📨 ارسال‌های معوق','findpage'=>'🔎 نتیجه جست‌وجو','lost'=>'📉 مشتریان بدون سرویس فعال'];
    $msg='<b>'.$titles[$kind].'</b> · صفحه '.($page+1);
    $rows=[];
    if($kind==='findpage'){
        $term=v2raystore_getSettingValue('DESK_SEARCH_'.$from_id,'');
        if($term===''){v2deskShow('جست‌وجوی جدید انجام دهید.',[[v2deskBtn('جست‌وجو','find')]]);return;}
        $num=preg_match('/^[0-9]+$/D',$term)?(int)$term:0;
        $query=str_replace(' ','',$term);
        $sql="SELECT hits.*,u.name,u.username FROM (
            SELECT 'user' kind,userid ref,userid uid,CONVERT(name USING utf8mb4) COLLATE utf8mb4_general_ci label FROM users
                WHERE userid=? OR LOCATE(?,username)>0 OR LOCATE(?,name)>0
            UNION ALL SELECT 'cfg',id,userid,CONVERT(remark USING utf8mb4) COLLATE utf8mb4_general_ci FROM orders_list
                WHERE status=1 AND (id=? OR userid=? OR LOCATE(?,REPLACE(remark,' ',''))>0 OR uuid=? OR LOCATE(?,link)>0)
            UNION ALL SELECT 'pay',id,user_id,CONVERT(hash_id USING utf8mb4) COLLATE utf8mb4_general_ci FROM pays WHERE user_id=? OR hash_id=? OR id=?
        ) hits LEFT JOIN users u ON u.userid=hits.uid ORDER BY (hits.label=?) DESC,kind DESC,ref DESC".$limit;
        $q=eqSql($sql,$num,$term,$term,$num,$num,$query,$term,$term,$num,$term,$num,$term);
        $rows[]=[v2deskBtn('🔎 جست‌وجوی جدید','find')];
    }elseif($kind==='lost'){
        // Do not count a customer whose other paid service is still active, unlimited or not started.
        $q=eqSql("SELECT x.uid,x.uid ref,'user' kind,u.name,u.username,x.ended FROM (
            SELECT userid uid,
            MAX(CASE WHEN expire_date>0 AND expire_date<=UNIX_TIMESTAMP() THEN expire_date ELSE 0 END) ended
            FROM orders_list WHERE status=1 AND amount>0 AND COALESCE(agent_bought,0)=0
            GROUP BY userid HAVING SUM(CASE WHEN (expire_date>0 AND expire_date<=UNIX_TIMESTAMP()) OR notif_kind LIKE 'finished_volume%' OR notif_kind LIKE 'trash%' THEN 0 ELSE 1 END)=0
            UNION ALL SELECT d.uid,d.ended FROM desk_expired d WHERE NOT EXISTS
                (SELECT 1 FROM orders_list a WHERE a.userid=d.uid AND a.status=1 AND a.amount>0 AND COALESCE(a.agent_bought,0)=0)
        ) x JOIN users u ON u.userid=x.uid ORDER BY x.ended DESC,x.uid".$limit);
        $msg.="\nبر اساس سرویس‌های پولی مستقیم و حذف‌های خودکار از این نسخه؛ تست و فروش نماینده حساب نمی‌شود.";
    }else{
        $where=$kind==='queue'?v2deskFailed():v2deskProblem().($kind==='seen'?' AND desk_seen>0':' AND desk_seen=0');
        $q=eqSql("SELECT 'pay' kind,id ref,user_id uid,hash_id label,state,auto_tries FROM pays WHERE $where ORDER BY id DESC".$limit);
        if($kind==='errors' && (int)$GLOBALS['admin']===(int)$GLOBALS['from_id'])
            $rows[]=[['text'=>'🧹 رد همهٔ رسیدهای قدیمی','callback_data'=>'oldRcpt']];
        if($kind==='errors')$rows[]=[v2deskBtn('📂 بررسی‌شده‌ها','seen_0'),v2deskBtn('تازه‌سازی','errors_'.$page)];
        if($kind==='queue')$msg.="\nشامل پیام‌های زمان‌بندی‌شده و ارسال‌های ناموفق است.";
    }
    $list=$q->fetch_all(MYSQLI_ASSOC);
    foreach(array_slice($list,0,5) as $i=>$r){
        $n=$skip+$i+1;$uid=(int)$r['uid'];$ref=(int)$r['ref'];
        $type=['user'=>'کاربر','pay'=>'پرداخت','cfg'=>'کانفیگ'][$r['kind']];
        $label=v2raystore_h($r['label']??$r['name']??'');
        $msg.="\n\n$n. $type · <code>$label</code>\n🆔 <code>$uid</code>";
        if(isset($r['state']))$msg.=' · '.v2deskState($r['state']);
        if($kind==='lost')$msg.=$r['ended']?' · آخرین پایان ثبت‌شده: '.v2hist_date($r['ended']):' · پایان حجم / سطل زباله';
        $btn=match($r['kind']){
            'user'=>v2deskBtn("$n. مشخصات","user_$uid"),
            'cfg'=>['text'=>"$n. جزئیات",'callback_data'=>"userOrderDetails".$ref."_0"],
            'pay'=>v2deskBtn("$n. بررسی","pay_{$ref}_{$kind}_$page")
        };
        $rows[]=[$btn,v2deskPv($uid,$r['username']??'')];
    }
    if(!$list)$msg.="\nموردی پیدا نشد.";
    v2deskNav($rows,$kind,$page,count($list)>5);
    v2deskShow($msg,$rows);
}
function v2deskState($state){
    return ['pending'=>'در انتظار پرداخت','sent'=>'رسید ثبت شده','approval_review'=>'نیازمند تطبیق دستی','approved'=>'تأیید شده','auto_processing'=>'در حال تأیید','processing'=>'در پردازش','wallet_processing'=>'تسویه کیف پول','cancel_processing'=>'در حال لغو','auto_cancelled'=>'لغو شده','declined'=>'رد شده','paid'=>'پرداخت شده','paid_with_wallet'=>'پرداخت با کیف پول','cancelled_by_user'=>'انصراف مشتری'][$state]??v2raystore_h($state);
}
function v2deskPay($id,$back,$info=''){
    global $from_id,$admin;
    $p=eqSql('SELECT * FROM pays WHERE id=?',$id)->fetch_assoc();
    if(!$p){v2deskShow('پرداخت پیدا نشد.',[],$back);return;}
    $uid=(int)$p['user_id'];$hash=v2raystore_h($p['hash_id']);
    $msg=$info."\n🔖 <code>$hash</code> · ".v2deskState($p['state'])."\n👤 <code>$uid</code> · ".v2raystore_h(v2raystore_getUsernameByUserId($uid))."\n💳 ".v2deskPrice($p);
    $msg.="\nنوع: ".v2raystore_h(v2raystore_cartToCartReceiptTypeTitle($p))."\nتلاش خودکار: ".(int)$p['auto_tries']." از ۳\nثبت: ".v2hist_date($p['sent_date']?:$p['request_date']);
    if($p['approval_error'])$msg.="\n⚠️ ".v2raystore_h($p['approval_error']);
    if($p['state']==='sent' && $p['desk_hold'])$msg.="\n🛑 فقط دستی · ".([1=>'بررسی کامل نشده',2=>'فایل رسید تکراری',3=>'بررسی ناقص'][$p['desk_hold']]??'');
    $rows=[[v2deskPv($uid,v2raystore_getUsernameByUserId($uid)),v2deskBtn('مشخصات','user_'.$uid)]];
    if($p['receipt_file_id'] && in_array((int)$from_id,array_map('intval',v2raystore_getOrderAdminRecipients()),true))$rows[]=[v2deskBtn('🧾 مشاهده رسید','photo_'.$id)];
    if($p['type']==='RENEW_ACCOUNT'){
        $oid=v2raystore_getRenewOrderIdFromPay($p);
        if($oid>0 && eqSql('SELECT id FROM orders_list WHERE id=? AND userid=? AND status=1',$oid,$uid)->fetch_row())
            $rows[]=[['text'=>'📦 کانفیگ مرتبط','callback_data'=>'userOrderDetails'.$oid.'_0']];
    }
    if($p['state']==='approved'){
        $job=json_decode((string)$p['delivery_data'],true)?:[];
        $msg.="\nتلاش ارسال: ".(int)($job['attempt']??0);
        foreach(['customer'=>'لینک مشتری','report'=>'گزارش','status'=>'وضعیت رسید'] as $k=>$label)
            if(isset($job[$k]))$msg.="\n$label: ".($job[$k]?'انجام شد':'معوق');
        if(empty($job['report']) && isset($job['error']))$msg.="\n".v2raystore_h($job['error']);
        if($p['delivery_due'] || in_array(false,array_intersect_key($job,array_flip(['customer','report','status'])),true))
            $rows[]=[v2deskBtn('🔁 ارسال مجدد موارد معوق',"retry_$id")];
    }
    if($p['receipt_due'])$rows[]=[v2deskBtn('ارسال مجدد رسید به مدیریت',"receipt_$id")];
    if($p['fail_due'] || $p['desk_notice'])$rows[]=[v2deskBtn('تلاش مجدد اعلان خطا',"notice_$id")];
    if($p['state']==='approval_review'){
        $msg.="\nابتدا نتیجه پنل و گردش مالی را بررسی کنید. عملیات سرویس تکرار نمی‌شود.";
        if($p['desk_settle'] && (int)$admin===(int)$from_id)$rows[]=[v2deskBtn('بررسی تسویه کیف پول',"settle_$id")];
    }
    if($p['state']==='approval_review'||$p['state']==='sent')
        $rows[]=[v2deskBtn($p['desk_seen']?'بازگردانی به لیست':'علامت بررسی شد (بدون تأیید)',($p['desk_seen']?'undo_':'seenpay_').$id)];
    $rows[]=[v2deskBtn('🔄 تازه‌سازی',"pay_{$id}_$back")];
    v2deskShow(trim($msg),$rows,$back);
}

function v2deskSettle($id,$token){
    global $admin,$from_id;
    if((int)$from_id!==(int)$admin)return;
    $p=eqSql("SELECT * FROM pays WHERE id=? AND state='approval_review' AND desk_settle IS NOT NULL",$id)->fetch_assoc();
    $s=json_decode($p['desk_settle']??'',true);
    if(!$s || $s['uid']!=$p['user_id'] || $s['price']!=$p['price'] || $s['quote']!=$p['wallet_quote']){
        v2deskShow('وضعیت تغییر کرده یا سند معتبر تسویه پیدا نشد.',[],'errors_0');return;
    }
    $due=$s['wallet']?$s['price']:$s['quote'];
    $key='DESK_CONFIRM_'.$from_id;
    if(!$token){
        $nonce=bin2hex(random_bytes(8));
        v2raystore_setSettingValue($key,"$id:$nonce:".time());
        v2deskShow("⚠️ فقط پس از تطبیق دستی پنل و موجودی تأیید کنید.\nکد: <code>".v2raystore_h($p['hash_id'])."</code>\nکاربر: ".$s['uid']."\nکسر از کیف پول: ".number_format($due)." تومان\nسرویس باید قبلاً اعمال شده و مبلغ کسر نشده باشد. این دکمه فقط تسویه را ثبت می‌کند.",[[v2deskBtn('تأیید کسر و ثبت تسویه',"commit_{$id}_$nonce",'danger')]],'pay_'.$id);
        return;
    }
    $saved=explode(':',v2raystore_getSettingValue($key,''));
    if(count($saved)!==3 || (int)$saved[0]!==$id || !hash_equals($saved[1],$token) || (int)$saved[2]<time()-120){
        v2deskShow('مهلت تأیید تمام شد.',[],'pay_'.$id);return;
    }
    v2raystore_setSettingValue($key,'');
    $lock='v2wallet:'.substr(hash('sha256',($GLOBALS['dbName']??'').':'.$s['uid']),0,48);
    if(!eqSql('SELECT GET_LOCK(?,0)',$lock)->fetch_row()[0]){v2deskShow('کیف پول در حال استفاده است.',[],'pay_'.$id);return;}
    try{
        $ok=v2raystore_finishDeferredWallet($p,$s['auto'],$s['stamp'],$s['orders'],$s);
    }finally{eqSql('SELECT RELEASE_LOCK(?)',$lock);}
    v2deskPay($id,'errors_0',$ok?'✅ تسویه ثبت شد.':'تسویه انجام نشد. موجودی و وضعیت را بررسی کنید.');
}
function v2deskHandle(){
    global $data,$from_id,$chat_id,$userInfo,$text,$message_id,$admin,$buttonValues;
    $cb=(string)($data??'');
    $waiting=($userInfo['step']??'')==='deskSearch';
    if(!$waiting && !str_starts_with($cb,'desk_'))return;
    if(!$from_id || (int)$chat_id!==(int)$from_id || !v2seg_isAdmin())return;
    if($waiting && $cb!=='' && !str_starts_with($cb,'desk_')){setUser();return;}
    try{
        if($waiting && $cb===''){
            $term=ltrim(trim((string)$text),'@');
            if(str_starts_with($term,'/') || $term===($buttonValues['cancel']??null)){setUser();return;}
            if(!$term || strlen($term)>180 || str_contains($term,'://')){
                sendMessage('نام، یوزرنیم، شناسه، UUID یا کد پرداخت را بفرستید.',v2raystore_inlineKeyboardJson([[v2deskBtn('لغو','home')]]));exit;
            }
            setUser();
            v2raystore_setSettingValue('DESK_SEARCH_'.$from_id,$term);
            v2deskList('findpage',0);exit;
        }
        if($waiting)setUser();
        alert('');
        $action=substr($cb,5);
        if($action==='home'){
            v2deskShow('🩺 <b>مرکز مدیریت</b> · همه مشتریان',[
                [v2deskBtn('🩺 سلامت ربات','health_0'),v2deskBtn('🔎 جست‌وجوی سراسری','find')],
                [v2deskBtn('⚠️ سفارش‌های مشکل‌دار','errors_0'),v2deskBtn('📨 پیام‌های معوق','queue_0')],
                [v2deskBtn('📉 مشتریان ازدست‌رفته','lost_0')],
                [['text'=>'⬅️ بازگشت','callback_data'=>'cgManage_legacy']]
            ],null);
        }elseif($action==='policy'){
            if(v2raystore_receiptCheckSettings()['enabled'])v2raystore_setSettingValue('DESK_STRICT',v2deskStrict()?'0':'1');
            editText($message_id,v2raystore_receiptCheckMenuText(),v2raystore_receiptCheckMenuKeys(),'HTML');
        }elseif($action==='find'){
            setUser('deskSearch');
            v2deskShow('نام، یوزرنیم، آیدی عددی، نام یا شناسه کانفیگ، UUID یا کد پرداخت را بفرستید.',[]);
        }elseif(preg_match('/^(health|findpage|lost|queue|errors|seen)_(\d{1,6})$/D',$action,$m)){
            if($m[1]==='health')v2deskHealth((int)$m[2]);
            else v2deskList($m[1],(int)$m[2]);
        }elseif(preg_match('/^user_(\d+)$/D',$action,$m)){
            $uid=(int)$m[1];
            $keys=getUserInfoKeys($uid);
            sendMessage('👤 <code>'.$uid.'</code>',$keys,'HTML');
        }elseif(preg_match('/^pay_(\d+)(?:_((?:findpage|errors|queue|seen)_\d+|home))?$/D',$action,$m)){
            v2deskPay((int)$m[1],$m[2]??'home');
        }elseif(preg_match('/^(settle|commit)_(\d+)(?:_([a-f0-9]{16}))?$/D',$action,$m)){
            v2deskSettle((int)$m[2],$m[1]==='commit'?($m[3]??''):'');
        }elseif(preg_match('/^(photo|retry|receipt|notice|seenpay|undo)_(\d+)$/D',$action,$m)){
            $id=(int)$m[2];
            $p=eqSql('SELECT * FROM pays WHERE id=?',$id)->fetch_assoc();
            if(!$p){v2deskShow('پرداخت پیدا نشد.',[]);exit;}
            if($m[1]==='photo'){
                if(!in_array((int)$from_id,array_map('intval',v2raystore_getOrderAdminRecipients()),true)){sendMessage('مجوز دریافت رسید ندارید.');exit;}
                $keys=$p['state']==='sent'?v2raystore_adminReceiptKeyboardByPay($p):null;
                $r=v2raystore_sendAdminPaymentPhotoToChat($from_id,$p['hash_id'],$p['receipt_file_id'],v2raystore_buildCartToCartReceiptAdminMessage($p),$keys,'HTML');
                if(empty($r['ok']))sendMessage('ارسال عکس رسید ناموفق بود.');
                exit;
            }
            $changed=match($m[1]){
                'retry'=>eqSql("UPDATE pays SET delivery_due=UNIX_TIMESTAMP() WHERE id=? AND state='approved' AND ".v2deskFailed()." AND (delivery_due>0 OR delivery_data REGEXP '\"(customer|report|status)\":false')",$id),
                'receipt'=>eqSql("UPDATE pays SET receipt_due=UNIX_TIMESTAMP() WHERE id=? AND receipt_due>0",$id),
                'notice'=>eqSql("UPDATE pays SET fail_due=IF(fail_due>0,UNIX_TIMESTAMP(),0),desk_notice=IF(desk_notice>0,UNIX_TIMESTAMP(),0) WHERE id=?",$id),
                default=>eqSql("UPDATE pays SET desk_seen=? WHERE id=? AND state IN ('approval_review','sent')",$m[1]==='undo'?0:time(),$id)
            };
            $mark=in_array($m[1],['seenpay','undo'],true);
            v2deskPay($id,$mark?'errors_0':'queue_0',$changed?($mark?'✅ فهرست به‌روز شد.':'✅ در صف اجرای بعدی قرار گرفت.'):'وضعیت تغییری نکرد.');
        }
    }catch(Throwable $e){
        error_log('Desk '.$e->getCode().' line '.$e->getLine());
        sendMessage('اطلاعات کامل دریافت نشد. وضعیت را از مرکز مدیریت بررسی کنید.',v2raystore_inlineKeyboardJson([[v2deskBtn('مرکز مدیریت','home')]]));
    }
    exit;
}
