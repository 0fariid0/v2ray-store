<?php
function v2trialOrder($o){
    if(!is_array($o) || !isset($o['amount']) || (float)$o['amount']!=0)return false;
    if(empty($o['id']))return false;
    $row=eqSql('SELECT EXISTS(SELECT 1 FROM test_account_usage WHERE order_id=?) AS trial,
        (SELECT price FROM server_plans WHERE id=?) AS price',$o['id'],$o['fileid']??0)->fetch_assoc();
    if(!empty($row['trial']))return true;
    if(isset($row['price']))return (float)$row['price']==0;
    return empty($o['agent_bought']) && preg_match('/^test-/i',trim($o['remark']??''))===1;
}
function v2trialLookup($sid,$uuid){
    if(!$sid || !$uuid || $uuid==='0')return false;
    $q=eqSql('SELECT id,amount,remark,agent_bought,fileid FROM orders_list WHERE server_id=? AND uuid=? AND amount=0 AND status=1',$sid,$uuid);
    while($o=$q->fetch_assoc())if(v2trialOrder($o))return true;
    return false;
}
function v2trialMessage(){
    return "⏳ اکانت تست شما تموم شد.\nاگه از سرویس رضایت داشتید، از دکمه زیر خرید کنید.";
}
function v2trialBuy(){
    return [['text'=>'🛒 خرید سرویس','callback_data'=>'buySubscription','style'=>'success']];
}

// Only the approved renewal path calls the mutation endpoint.
function v2trashRead($server,$order,$mail=null){
    if(($server['type']??'')!=='sanaei_new')return null;
    $key=trim((string)($order['uuid']??''));
    $remark=trim((string)($order['remark']??''));
    if($key===''||$key==='0')return null;
    $discover=$mail===null;
    if($discover){
        $saved=json_decode(v2raystore_getSettingValue(v2id_key($order['server_id'],$key,$remark),'{}'),true);
        $mail=$saved['email']??$remark;
        // The panel email may have changed since the last customer lookup.
        if(!empty($order['id']) && v2raystore_schemaPatchDone('EXPIRY_DUAL_V1')){
            $watch=eqSql("SELECT mail,fingerprint FROM trash_watch WHERE oid=? AND phase IN ('checking','archived')",$order['id'])->fetch_assoc();
            if($watch && eqFingerprint($order,$server)===$watch['fingerprint'])$mail=$watch['mail'];
        }
    }
    if(!is_string($mail)||$mail==='')return null;
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/trash/usage','POST',['email'=>$mail,'credential'=>$key]);
    if($discover && ($r['obj']['absent']??false)===true){
        foreach(array_unique([$remark,v2id_name($remark)]) as $alt){
            if($alt===''||$alt===$mail)continue;
            $fallback=v2trashRead($server,$order,$alt);
            if($fallback!==false)return $fallback;
        }
    }
    if(($r['success']??false)!==true || !is_array($r['obj']??null))return null;
    $v=$r['obj'];
    if(($v['absent']??false)===true)return false;
    if(($v['email']??null)!==$mail || ($v['enable']??null)!==false)return null;
    foreach(['trashId','until','totalBytes','up','down','expiryTime'] as $k)if(!is_int($v[$k]??null))return null;
    if($v['trashId']<=0 || min($v['totalBytes'],$v['up'],$v['down'])<0)return null;
    return $v;
}
function v2trashSummary($v){
    $expiry=v2raystore_panelExpiryToSeconds($v['expiryTime']);
    $gb=$v['totalBytes']===0?null:round(max(0,$v['totalBytes']-$v['up']-$v['down'])/1073741824,2);
    return ['checked'=>true,'found'=>true,'source'=>'trash','trash'=>$v,'enabled'=>false,
        'expire_date'=>$expiry,'remaining_days'=>v2raystore_formatRemainingDaysNumber($expiry),
        'remaining_days_text'=>v2raystore_formatRemainingDaysText($expiry),
        'remaining_gb'=>$gb,'remaining_gb_text'=>$gb===null?'نامحدود':v2raystore_formatGbNumberForUser($gb)];
}
function v2trashDetails($order,$info,$adminView){
    global $botState,$buttonValues;
    $v=$info['trash'];
    $fmt=static fn($n)=>v2raystore_formatGbNumberForUser(round($n/1073741824,3)).' GB';
    $used=$v['up']+$v['down'];
    $total=$v['totalBytes'];
    $date=static fn($ms)=>jdate('Y/m/d H:i',intdiv($ms,1000),'','Asia/Tehran');
    $msg="🗑 <b>سطل زباله · غیرفعال</b>\n".htmlspecialchars($v['email'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
        ."\n📦 حجم کل: ".($total?$fmt($total):'نامحدود')
        ."\n📊 مصرف: ".$fmt($used)."\n🔋 باقی‌مانده: ".($total?$fmt(max(0,$total-$used)):'نامحدود')
        ."\n📅 انقضا: ".($v['expiryTime']>0?$date($v['expiryTime']):($v['expiryTime']<0?'از اولین اتصال':'نامحدود'))
        .("\n⏳ ".(!empty($v['purgePaused'])?'حذف خودکار متوقف است':'مهلت بازیابی: '.$date($v['until'])))."\nبا تأیید تمدید، همین سرویس بازیابی می‌شود.";
    $trial=v2trialOrder($order);
    if($trial)$msg=$adminView?explode("\n⏳",$msg,2)[0]:v2trialMessage();
    $keys=[];
    if($trial && !$adminView)$keys[]=v2trialBuy();
    if($adminView)$keys[]=[['text'=>'📜 تاریخچه','callback_data'=>'cfgHist_open_'.(int)$order['id'].'_0']];
    if(!$trial && !$adminView && !v2opsLocked($order) && ($botState['renewAccountState']??'off')==='on')$keys[]=[['text'=>'♻️ بازیابی و تمدید','callback_data'=>'renewAccount'.(int)$order['id']]];
    $keys[]=[['text'=>$buttonValues['back_button']??'بازگشت','callback_data'=>$adminView?'adminConfigsMenu':(!empty($order['agent_bought'])?'agentConfigsList':'mySubscriptions')]];
    return ['msg'=>$msg,'keyboard'=>v2raystore_inlineKeyboardJson($keys)];
}
function v2trashApply($server,$order,$sync,$volume,$expiry,$reset){
    if(v2trialOrder($order))return (object)['success'=>false,'msg'=>'اکانت تست قابل تمدید نیست.'];
    $v=$sync['trash'];
    $added=(int)floor($volume*1073741824);
    if($added<0 || $expiry<0)return (object)['success'=>false,'msg'=>'پلن نامعتبر'];
    $total=$reset?$added:$v['totalBytes']+$added;
    $req=['email'=>$v['email'],'credential'=>trim((string)$order['uuid']),'trashId'=>$v['trashId'],
          'totalBytes'=>$total,'expiryTime'=>$expiry*1000,'resetUsage'=>$reset,'inboundIds'=>$sync['desired_ids']];
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/trash/renew','POST',$req);
    if(($r['success']??null)===false)return (object)$r;
    if(($r['success']??null)!==true || ($r['obj']['restored']??null)!==true)return null;
    return (object)$r;
}
