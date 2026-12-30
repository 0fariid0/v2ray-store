<?php
// The preview and the final write share the same eligibility checks.
function v2oldReason(){
    return "CASE
        WHEN COALESCE(p.payid,'')<>'' OR COALESCE(p.auto_approved,0)<>0 OR COALESCE(p.auto_approved_date,0)<>0
          OR COALESCE(TRIM(p.auto_approved_orders),'') NOT IN ('','[]') OR p.delivery_due<>0 THEN 'پرداخت یا تحویل ثبت‌شده'
        WHEN COALESCE(p.wallet_used,0)<>0 OR COALESCE(p.payment_method,'')='wallet' OR COALESCE(p.desk_settle,'')<>'' THEN 'کیف پول یا تسویه'
        WHEN COALESCE(p.hash_id,'')='' THEN 'بدون کد پرداخت'
        WHEN EXISTS(SELECT 1 FROM orders_list o WHERE o.auto_pay_hash=CAST(p.hash_id AS BINARY)) THEN 'سفارش متصل'
        ELSE '' END";
}
function v2oldStamp(){
    return "COALESCE(NULLIF(p.sent_date,0),p.request_date,0)";
}
function v2oldFingerprint(){
    return "SHA2(CONCAT_WS(':',p.hash_id,p.user_id,COALESCE(p.receipt_file_id,''),p.price,COALESCE(p.sent_date,0),p.request_date),256)";
}
function v2oldPreview($uid,$days,$legacy=false){
    $token=bin2hex(random_bytes(12));
    $cut=time()-86400*$days;
    $stamp=v2oldStamp();
    $reason=v2oldReason();
    $fingerprint=v2oldFingerprint();
    $mode=$legacy?'COALESCE(p.sent_date,0)=0':'p.sent_date>0';
    eqSql("DELETE FROM v2_old_receipts WHERE stamp<UNIX_TIMESTAMP()-300");
    $n=eqSql("INSERT INTO v2_old_receipts(token,uid,stamp,cutoff,oid,sent,fingerprint)
        SELECT ?,?,UNIX_TIMESTAMP(),?,p.id,$stamp,$fingerprint
        FROM pays p WHERE p.state='sent' AND $mode AND $stamp>0 AND $stamp<? AND ($reason)=''",$token,$uid,$cut,$cut);
    $counts=[];
    $q=eqSql("SELECT CASE WHEN $stamp<=0 THEN 'بدون تاریخ معتبر'
        WHEN $stamp>=? THEN 'جدیدتر از مهلت'
        WHEN ($reason)<>'' THEN ($reason)
        WHEN COALESCE(p.sent_date,0)=0 THEN 'فقط تاریخ سفارش'
        ELSE 'دارای تاریخ رسید' END category,COUNT(*) n
        FROM pays p WHERE p.state='sent' GROUP BY category",$cut);
    while($row=$q->fetch_assoc())$counts[$row['category']]=(int)$row['n'];
    return [$token,$n,$cut,$counts];
}
function v2oldApply($uid,$token){
    $n=eqSql("UPDATE pays p JOIN v2_old_receipts r ON p.id=r.oid
        SET p.state='declined',p.cancel_reason='رد گروهی بی‌صدا',p.cancelled_date=UNIX_TIMESTAMP(),
        p.wallet_quote=0,p.duplicate_receipt_pending=0,p.desk_hold=0,p.desk_missing=NULL,
        p.receipt_due=0,p.fail_due=0,p.desk_notice=0
        WHERE r.token=? AND r.uid=? AND r.stamp>UNIX_TIMESTAMP()-300
        AND p.state='sent' AND r.sent>0 AND r.sent<r.cutoff AND ".v2oldStamp()."=r.sent
        AND r.fingerprint=".v2oldFingerprint()." AND (".v2oldReason().")=''",$token,$uid);
    eqSql("DELETE FROM v2_old_receipts WHERE token=? AND uid=?",$token,$uid);
    return $n;
}
function v2oldHandle(){
    global $data,$from_id,$chat_id,$admin,$message_id,$update;
    if(!str_starts_with((string)$data,'oldRcpt'))return;
    if(empty($update->callback_query) || !$admin || $from_id!=$admin || $chat_id!=$admin)exit;
    $rows=[];
    try{
        if(preg_match('/^oldRcptDo([a-f0-9]{24})$/D',$data,$m)){
            $n=v2oldApply($admin,$m[1]);
            $msg=$n?"✅ $n رسید قدیمی بدون پیام به مشتری رد شد.":"تغییری انجام نشد. پیش‌نمایش منقضی شده یا وضعیت رسیدها تغییر کرده است.";
            $rows[]=[['text'=>'بررسی دوباره','callback_data'=>'oldRcpt']];
        }elseif(preg_match('/^oldRcpt(L)?(7|30|60|90)?$/D',$data,$m)){
            $days=(int)($m[2]??30);
            $legacy=!empty($m[1]);
            $prefix=$legacy?'oldRcptL':'oldRcpt';
            [$token,$n,$cut,$counts]=v2oldPreview($admin,$days,$legacy);
            $date=jdate('Y/m/d H:i',$cut);
            $basis=$legacy?'تاریخ سفارش (زمان ارسال رسید ثبت نشده)':'تاریخ ارسال رسید';
            $msg="🧹 رد بی‌صدای رسیدهای قدیمی\nملاک: $basis\nقبل از $date · بیش از $days روز\n\nکل رسیدهای منتظر: ".array_sum($counts);
            foreach($counts as $label=>$count)$msg.="\n• $label: $count";
            $msg.="\n\n<b>قابل رد در این بخش: $n</b>";
            if($legacy)$msg.="\n⚠️ زمان ارسال این رسیدها مشخص نیست و ممکن است دیرتر از سفارش ارسال شده باشند.";
            $msg.="\nسابقه می‌ماند و پیامی به مشتری نمی‌رود. اعتبار تأیید: ۵ دقیقه";
            foreach([7,30,60,90] as $d)$rows[0][]=['text'=>($days===$d?'✓ ':'')."$d روز",'callback_data'=>$prefix.$d];
            if($legacy || !empty($counts['فقط تاریخ سفارش']))$rows[]=[['text'=>$legacy?'نمایش رسیدهای تاریخ‌دار':'بررسی جداگانه با تاریخ سفارش','callback_data'=>($legacy?'oldRcpt':'oldRcptL').$days]];
            if($n)$rows[]=[['text'=>$legacy?"رد $n مورد بر اساس تاریخ سفارش":"رد همهٔ $n رسید قدیمی بدون پیام",'style'=>'danger','callback_data'=>'oldRcptDo'.$token]];
        }else exit;
    }catch(Throwable $e){
        error_log('receipt cleanup: '.$e->getCode());
        $msg='بررسی وضعیت رسیدها ممکن نشد. فهرست را دوباره بررسی کنید.';
    }
    $rows[]=[['text'=>'⬅️ بازگشت','callback_data'=>'adminPaymentChecksMenu']];
    editText($message_id,$msg,v2raystore_inlineKeyboardJson($rows),'HTML');
    exit;
}

// Store only read routes. Never replay a payment, toggle or destructive action on Back.
function v2navPlain($cb){return preg_replace('/_ucg_(legacy|new)$/D','',$cb);}
function v2navRead($raw,$staff){
    $cb=v2navPlain($raw);
    if(preg_match('/^(mainMenu|mySubscriptions|changeOrdersPage\d+|agentConfigsList|changeAgentOrder\d+|orderDetails\d+(?:_\d+)?|myInfo)$/D',$cb))return true;
    if(!$staff)return false;
    if(preg_match('/^admin([A-Za-z]+)Menu$/D',$cb,$m))return isset(v2raystore_adminMenuTree()[$m[1]]);
    return v2raystore_isAdminReadScreen($cb)
        || preg_match('/^(managePanel|cg(?:Manage|Stats|Common|Broadcast)_(legacy|new)|cgCustomers_(legacy|new)_\d+|cgBuyers_\d+|cgLegacySettings|cgNewReports|cgNewPayments|cgReportChoose_(summary|day)|receiptDuplicateSettings|reportChannelSettingsMenu|reportBackupSettingsMenu|reportPanelDbBackupMenu|autoApproveTypesMenu|autoApproveBlockedUsers|receiptContact|userOrderDetails\d+_\d+|oldRcptL?(?:7|30|60|90)?)$/D',$cb)
        || preg_match('/^desk_(home|(?:errors|queue|seen|findpage|lost|health)_\d+|pay_\d+(?:_(?:home|(?:errors|queue|seen|findpage)_\d+))?)$/D',$cb)
        || preg_match('/^monthlyReport(?:Menu_(?:summary|day)|Year_(?:summary|day)_\d{4}|Month_day_\d{4}_\d{1,2})(?:_cg_(all|legacy|new))?$/D',$cb);
}
function v2navFamily($cb){
    $cb=v2navPlain($cb);
    foreach(['mySubscriptions|changeOrdersPage\d+','agentConfigsList|changeAgentOrder\d+','agentsList|nextAgentList\d+','serversSetting|nextServerPage\d+','categoriesSetting|nextCategoryPage\d+','oldRcptL?\d*'] as $family)
        if(preg_match('/^(?:'.$family.')$/D',$cb))return $family;
    if(preg_match('/^((?:userOrderDetails|orderDetails)\d+)_\d+$/D',$cb,$m))return $m[1];
    return preg_replace('/^((?:desk_(?:errors|queue|seen|findpage|lost|health)|cgCustomers_(?:new|legacy)|cgBuyers)_)\d+$/D','$1',$cb);
}
function v2navStart(){
    global $from_id,$chat_id,$admin,$userInfo,$data,$update;
    if(!$from_id || $from_id!=$chat_id || empty($update->callback_query))return;
    $staff=$from_id==$admin || !empty($userInfo['isAdmin']);
    $path=[];$back=str_starts_with((string)$data,'navBack_');
    foreach($update->callback_query->message->reply_markup->inline_keyboard??[] as $row)foreach($row as $b){
        $cb=$b->callback_data??'';
        if(!preg_match('/^navBack_([a-f0-9]{24})$/D',$cb,$m) || ($back && $cb!==$data))continue;
        try{
            $r=eqSql("SELECT trail FROM v2_nav WHERE token=? AND uid=? AND stamp>UNIX_TIMESTAMP()-604800",$m[1],$from_id)->fetch_assoc();
            $saved=json_decode($r['trail']??'',true);
            if(!$saved || $saved['staff']!==$staff)continue;
            $path=$saved['path'];
            $GLOBALS['navOriginal']=json_decode(json_encode($update->callback_query->message->reply_markup));
            $b->callback_data=$saved['native'];
            if($back){
                array_pop($path);
                $data=end($path);
                if(!$data || !v2navRead($data,$staff))break 2;
                if($staff)foreach(array_reverse($path) as $ancestor){
                    if(preg_match('/(?:^cgManage_|_ucg_)(new|legacy)$/D',$ancestor,$g)){
                        $GLOBALS['v2seg_shared_context']=$g[1];break;
                    }
                }
                if($staff && ($userInfo['step']??'none')!=='none'){
                    setUser();setUser('','temp');$userInfo['step']='none';
                }
            }
        }catch(Throwable $e){if($back)$data='navBack_invalid';}
        break 2;
    }
    if($back && (!$data || str_starts_with($data,'navBack_') || !v2navRead($data,$staff))){
        alert('این منو قدیمی است. دوباره /start بزنید.');exit;
    }
    $GLOBALS['navState']=compact('path','staff','back','data');
}
function v2navOut($method,&$payload){
    global $from_id,$navState,$buttonValues;
    if(($payload['chat_id']??0)!=$from_id || !in_array($method,['sendMessage','editMessageText','editMessageReplyMarkup'],true))return;
    $markup=$payload['reply_markup'];
    $keys=is_string($markup)?json_decode($markup,true):$markup;
    if(empty($keys['inline_keyboard']))return;
    ['path'=>$path,'staff'=>$staff,'data'=>$raw,'back'=>$back]=$navState;
    if(in_array($raw,['managePanel','adminMainMenu'],true) && ($GLOBALS['data']??'')==='cgManage_legacy'){
        $raw='cgManage_legacy';$path=[];$back=false;
    }
    $current=v2navPlain($raw);
    if(in_array($current,['mainMenu','adminMainMenu','managePanel','adminUsersMenu'],true))return;
    try{
        $known=v2navRead($raw,$staff);
        if(!$known && !$path)return;
        if($staff && $current==='desk_find' && $path){
            // Search is a prompt, not a screen to replay.
            $path[]='desk_find';
            $known=$back=true;
        }
        foreach($keys['inline_keyboard'] as $i=>$row)foreach($row as $j=>$b){
            $native=$b['callback_data']??'';
            $label=$b['text']??'';
            if(!$native)continue;
            if(!preg_match('/بازگشت|برگشت|⬅.*(?:انتخاب گروه|سال‌ها|ماه‌ها|روزها)/u',$label)
                && !in_array($label,[$buttonValues['back_button']??null,$buttonValues['back_to_main']??null],true))continue;
            if(!v2navRead($native,$staff))continue;
            if(!$known){
                // Mutations which redraw the current view retain that view's parent.
                if(!preg_match('/^(?:changeBot|quickReportBackupNow|cgToggle_|toggle|desk_(?:seenpay|undo|notice|receipt|retry)|oldRcptDo)/i',$current))return;
            }elseif(!$back){
                if(preg_match('/^cgManage_/',$current))$path=[];
                foreach($path as $k=>$route)if(v2navFamily($route)===v2navFamily($raw)){
                    $path=array_slice($path,0,$k);break;
                }
                if(!$path && v2navPlain($native)!==$current)$path[]=$native;
                $path[]=$raw;
            }
            if(count($path)<2)return;
            $path=array_slice($path,-24);
            $token=bin2hex(random_bytes(12));
            if(random_int(1,80)===1)eqSql("DELETE FROM v2_nav WHERE stamp<UNIX_TIMESTAMP()-604800 LIMIT 500");
            eqSql("INSERT INTO v2_nav VALUES(?,?,UNIX_TIMESTAMP(),?)",$token,$from_id,json_encode(compact('staff','path','native')));
            $keys['inline_keyboard'][$i][$j]['callback_data']='navBack_'.$token;
            $payload['reply_markup']=is_string($markup)?json_encode($keys,JSON_UNESCAPED_UNICODE):$keys;
            return;
        }
    }catch(Throwable $e){error_log('navigation fallback: '.$e->getCode());}
}
