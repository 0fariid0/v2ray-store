<?php
// Policy 2 owns its own queue. An archived order remains renewable even if
// the operator subsequently stops transfers or changes the waiting period.
function tqMenu($cb,$text,$mid){
    eqInit();
    $base='cleanOldConfigsTrash';
    $cancel=json_encode(['inline_keyboard'=>[[['text'=>'لغو','callback_data'=>$base,'style'=>'danger']]]]);
    if(!$cb){
        $n=strtr(trim((string)$text),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
        if(!preg_match('/^[0-9]{1,4}$/D',$n) || (int)$n>3650){
            sendMessage('عدد صحیح از ۰ تا ۳۶۵۰ بفرستید.',$cancel);
            return true;
        }
        eqSql('UPDATE expiry_policy SET grace=? WHERE id=2',(int)$n);
    }elseif($cb===$base.'Days'){
        setUser($cb);
        sendMessage("چند روز بعد از اتمام، سرویس به سطل منتقل شود؟\n۰ یعنی اولین بررسی پس از اتمام، ۱ یعنی بعد از ۲۴ ساعت. این عدد برای تمام صف انتظار تغییر می‌کند و روی مهلت بازیابی اثری ندارد.",$cancel);
        eqAck();return true;
    }elseif(preg_match('/^cleanOldConfigsTrashSwitch([01])$/D',$cb,$m)){
        eqSwitch((int)$m[1],2);
    }
    setUser();
    $p=eqPolicy(2);$on=$p['enabled'];$days=(int)$p['grace'];
    $msg="<b>♻️ حذف با سطل زباله</b>\n".($on?'🟢 فعال':'🔴 خاموش')." • انتقال: ".($days?"$days روز بعد از اتمام":"اولین بررسی پس از اتمام");
    $msg.="\nفقط سرویس‌هایی که بعد از شروع پایش تمام شوند. با روشن کردن این حالت، حذف قبلی متوقف می‌شود.\nتوقف حذف را از پنل انجام دهید. خاموش کردن ربات، شمارش پنل را متوقف نمی‌کند.";
    if($on){
        $msg.="\nآخرین پایش: ".($p['tick']?eqDate($p['tick']):'در انتظار اجرا');
        if(max($p['started'],$p['tick'])<time()-180)$msg.="\n⚠️ اجرای cleanOldConfigsWorker.php را بررسی کنید.";
        $bad=eqSql('SELECT GROUP_CONCAT(sid) FROM expiry_health WHERE generation=? AND failed=1',$p['generation'])->fetch_row()[0];
        if($bad)$msg.="\n⚠️ خطای خواندن سرور: ".substr($bad,0,100);
    }
    $from=" FROM trash_watch w JOIN orders_list o ON o.id=w.oid WHERE o.status=1 AND w.phase IN ('queued','checking','archived')";
    [$count,$archived]=eqSql("SELECT COUNT(*),SUM(w.phase='archived')".$from)->fetch_row();
    $msg.="\n\nدر انتظار: ".($count-$archived)." • در سطل: ".(int)$archived;
    $last=max(0,(int)ceil($count/5)-1);
    $page=preg_match('/Page(\d+)$/D',(string)$cb,$m)?min($last,(int)$m[1]):0;
    $states=[];
    $servers=eqSql("SELECT DISTINCT o.server_id".$from);
    while($server=$servers->fetch_row()){
        $sid=(int)$server[0];
        $mode=explode(':',v2raystore_getSettingValue('TRASH_STATUS_'.$sid,''))[0];
        $states[$sid]=match($mode){'paused'=>'⏸ حذف در پنل متوقف است','running'=>'','unknown'=>'⚠️ وضعیت پنل نامشخص؛ حذف متوقف است',default=>'در انتظار بررسی پنل'};
        if($states[$sid])$msg.="\nسرور $sid: ".$states[$sid];
    }
    $q=eqSql('SELECT w.*,o.server_id'.$from.' ORDER BY w.ended,w.oid LIMIT 5 OFFSET '.($page*5));
    while($w=$q->fetch_assoc()){
        $msg.="\n\n🔹 <code>".v2raystore_h($w['mail'])."</code> • ".eqReason($w['reason'])."\n";
        $msg.=$states[$w['server_id']]?:match($w['phase']){
            'archived'=>'مهلت بازیابی: '.eqDate((int)$w['notice']),
            'checking'=>'در انتظار تأیید پنل',
            default=>($w['notice']?:'انتقال: '.eqDate($w['ended']+$days*86400))
        };
    }
    $rows=[[['text'=>$on?'🔴 توقف انتقال':'🟢 فعال کردن','callback_data'=>$base.'Switch'.($on?0:1),'style'=>$on?'danger':'success'],
        ['text'=>'⏱ زمان انتقال','callback_data'=>$base.'Days']]];
    $nav=[];
    if($page)$nav[]=['text'=>'قبلی','callback_data'=>$base.'Page'.($page-1)];
    if($page<$last)$nav[]=['text'=>'بعدی','callback_data'=>$base.'Page'.($page+1)];
    if($nav)$rows[]=$nav;
    $rows[]=[['text'=>'🔄 تازه‌سازی','callback_data'=>$base.'Page'.$page],['text'=>'⬅️ بازگشت','callback_data'=>'cleanOldConfigsMenu']];
    $keys=json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
    if(!$cb)sendMessage($msg,$keys,'HTML');
    else{
        $r=editText($mid,$msg,$keys,'HTML');
        if(empty($r->ok)&&!str_contains(strtolower($r->description??''),'not modified'))sendMessage($msg,$keys,'HTML');
        eqAck();
    }
    return true;
}

// Missing status must never be treated as permission to delete.
function tqStatus($server,$fresh=false){
    static $cache=[];
    $sid=(int)$server['id'];
    if(!$fresh && array_key_exists($sid,$cache))return $cache[$sid];
    $cache[$sid]=null;
    $r=v2viewScope(fn()=>v2raystore_sanaeiRequestJson($server,'/panel/api/clients/trash/status'),3.0);
    $v=$r['obj']??null;
    if(($r['success']??false)!==true || !is_bool($v['purgePaused']??null)
        || ($v['retentionDays']??null)!==7 || !is_int($v['resumedAt']??0))return null;
    return $cache[$sid]=$v;
}
function tqRunning($server,$fresh=false){
    return (tqStatus($server,$fresh)['purgePaused']??null)===false;
}
function tqSyncStatus($server){
    $sid=(int)$server['id'];
    $key='TRASH_STATUS_'.$sid;
    $state=tqStatus($server,true);
    $prev=v2raystore_getSettingValue($key,'');
    $mode=$state===null?'unknown':($state['purgePaused']?'paused':'running');
    $resume=(int)($state['resumedAt']??0);
    $value=$mode.':'.$resume;
    if($prev===$value)return;
    if($mode==='running'){
        // Panel clock is authoritative, even if a full stop/start happened between scans.
        if($resume>0){
            $deadline=intdiv($resume,1000)+604800;
            eqSql("UPDATE trash_watch w JOIN orders_list o ON o.id=w.oid
                SET w.next_try=IF(w.next_try>=CAST(w.notice AS UNSIGNED),?,w.next_try),w.notice=?
                WHERE o.server_id=? AND w.phase='archived' AND CAST(w.notice AS UNSIGNED)<?",
                $deadline+2,$deadline,$sid,$deadline);
        }elseif($prev!==''){
            eqSql("UPDATE trash_watch w JOIN orders_list o ON o.id=w.oid SET w.next_try=0
                WHERE o.server_id=? AND w.phase='archived'",$sid);
        }
    }
    v2raystore_setSettingValue($key,$value);
}
function tqSupported($server){
    static $cache=[];
    $id=$server['id'];
    if(!isset($cache[$id])){
        $probe=bin2hex(random_bytes(16));
        $cache[$id]=v2trashRead($server,['uuid'=>$probe],$probe)===false;
    }
    return $cache[$id];
}
function tqReady($o,$w,$s){
    $index=eqIndex($s);
    $v=$index[$o['uuid']]??null;
    if(!$v || $v['mail']!==$w['mail'] || empty($v['hasTraffic']))return false;
    $keys=eqSql('SELECT uuid FROM orders_list WHERE server_id=? AND status=1 AND id<>?',$o['server_id'],$o['id']);
    while($other=$keys->fetch_assoc()){
        if(($index[$other['uuid']]['mail']??null)===$w['mail'])return false;
    }
    $fresh=eqRead($o,$s,$w['mail']);
    return $fresh && $fresh['quota']==$w['quota'] && $fresh['expiry']==$w['expiry']
        && $fresh['used']>=$w['used'] && eqClock($fresh,time())===$w['reason'];
}

function tqNotify($o,$w,$v,$deadline){
    global $botState;
    $kind='trash_'.$v['trashId'];
    $old=(int)($o['notif_msg_id']??0);
    $prev=$o['notif_kind']??'';
    if($prev===$kind && $old>0)return true;
    $uid=(int)$o['userid'];
    $left=$deadline-time();
    if($left<=0 || !$uid)return false;
    $days=(int)ceil($left/86400);
    $time=$days>1?"حدود $days روز":'حداکثر یک روز';
    $msg="⛔️ کانفیگ <code>".v2raystore_h($w['mail'])."</code> به دلیل <b>".eqReason($w['reason'])."</b> غیرفعال شد.\n"
        ."⏳ فقط تا <b>".eqDate($deadline)."</b> ($time) برای بازیابی و تمدید فرصت دارید.\n"
        ."با تأیید تمدید، همین کانفیگ بازیابی می‌شود. بعد از این مهلت برای همیشه حذف می‌شود.";
    $rows=[];
    if(($botState['renewAccountState']??'off')==='on')$rows[]=[['text'=>'♻️ بازیابی و تمدید','callback_data'=>'renewAccount'.$o['id']]];
    $rows[]=[['text'=>'📦 کانفیگ‌های من','callback_data'=>empty($o['agent_bought'])?'mySubscriptions':'agentConfigsList']];
    if(v2trialOrder($o)){
        $msg=v2trialMessage();
        $rows=[v2trialBuy()];
    }
    $keys=json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
    $mid=0;
    if($old && str_starts_with($prev,'finished_')){
        $r=editText($old,$msg,$keys,'HTML',$uid);
        if(!empty($r->ok)||str_contains(strtolower($r->description??''),'not modified'))$mid=$old;
        elseif(($r->error_code??0)!=400)return false;
    }
    if(!$mid){
        $r=sendMessage($msg,$keys,'HTML',$uid);
        if(empty($r->ok)||empty($r->result->message_id))return false;
        $mid=(int)$r->result->message_id;
    }
    eqSql('UPDATE orders_list SET notif=-2,notif_kind=?,notif_msg_id=? WHERE id=? AND userid=? AND BINARY uuid=?',$kind,$mid,$o['id'],$uid,$o['uuid']);
    if($old && $old!==$mid && str_starts_with($prev,'low_'))delMessage($old,$uid);
    return true;
}

function tqProcess($id,$p){
    $w=eqSql('SELECT * FROM trash_watch WHERE oid=?',$id)->fetch_assoc();
    $o=eqSql('SELECT o.*,sp.price plan_price FROM orders_list o LEFT JOIN server_plans sp ON sp.id=o.fileid WHERE o.id=? AND o.status=1',$id)->fetch_assoc();
    if(!$o||!$w)return;
    $s=v2raystore_orderServerConfig($o['server_id']);
    if(($s['type']??'')!=='sanaei_new'||eqFingerprint($o,$s)!==$w['fingerprint'])return;
    if(!tqRunning($s)){
        eqSql("UPDATE trash_watch w JOIN orders_list o ON o.id=w.oid SET w.next_try=?
            WHERE o.server_id=? AND w.phase IN ('queued','checking','archived') AND w.next_try<=?",
            time()+60,$s['id'],time());
        return;
    }
    if($w['phase']==='queued'){
        if(!$p['enabled'] || $w['generation']!=$p['generation'] || !$w['ended'])return;
        if(eqTest($o) && v2raystore_getTestAccountAutoDeleteState()!=='on')return;
        if(!tqSupported($s) || !tqReady($o,$w,$s)){
            eqSql("UPDATE trash_watch SET notice='⚠️ انتقال متوقف؛ پشتیبانی سطل، شناسه و آمار مصرف بررسی شود.',next_try=? WHERE oid=?",time()+300,$id);
            return;
        }
        $current=v2safeOrder($id);
        if(!$current||$current['status']!=1||eqFingerprint($current,$s)!==$w['fingerprint'])return;
        if(!tqRunning($s,true))return;
        if(eqSql("UPDATE trash_watch w JOIN expiry_policy p ON p.id=2
            SET w.phase='checking',w.notice=NULL,w.next_try=?
            WHERE w.oid=? AND w.phase='queued' AND p.enabled=1 AND p.generation=? AND w.ended+86400*p.grace<=?",
            time()+90,$id,$p['generation'],time())!==1)return;
        // An HTTP timeout does not imply failure. Reconcile from the panel
        // before any further mutation or notification.
        v2raystore_sanaeiRequestJson($s,'/panel/api/clients/del/'.rawurlencode($w['mail']),'POST');
        $w['phase']='checking';
    }
    $v=v2trashRead($s,$o,$w['mail']);
    if(!$v){
        $live=eqRead($o,$s,$w['mail']);
        if($live){
            $why=eqClock($live,time());
            eqSql("UPDATE trash_watch SET phase=?,reason=?,ended=0,notice=NULL,next_try=0 WHERE oid=? AND phase IN ('archived','checking')",
                $why?'excluded':'live',$why,$id);
            return;
        }
        if($v===false && $w['phase']==='archived' && (int)$w['notice']>0 && time()>=(int)$w['notice']){
            $w['notice']=eqReport($o,['quota'=>$w['quota'],'used'=>$w['used'],'expiry'=>$w['expiry'],'mail'=>$w['mail']],$w,time());
            eqFinish($o,$s,$w,true);
        }
        return;
    }
    $deadline=intdiv($v['until'],1000);
    if(!empty($v['purgePaused']) || $deadline<=time())return;
    if($w['phase']==='checking'){
        eqSql("UPDATE trash_watch SET phase='archived',notice=?,quota=?,used=?,expiry=?,next_try=? WHERE oid=?",
            $deadline,$v['totalBytes'],$v['up']+$v['down'],v2raystore_panelExpiryToSeconds($v['expiryTime']),time()+60,$id);
    }
    if(tqNotify($o,$w,$v,$deadline)){
        eqSql('UPDATE trash_watch SET notice=?,next_try=? WHERE oid=?',$deadline,$deadline+2,$id);
    }else eqSql('UPDATE trash_watch SET next_try=? WHERE oid=?',min(time()+300,$deadline+2),$id);
}

function tqRun($p){
    $until=microtime(true)+15;
    eqScan($p,$until);
    if(microtime(true)>=$until)return;
    $q=eqSql("SELECT oid FROM trash_watch WHERE next_try<=? AND
        (phase IN ('checking','archived') OR (?=1 AND phase='queued' AND generation=? AND ended>0 AND ended<=?))
        ORDER BY next_try,ended,oid LIMIT 5",time(),$p['enabled'],$p['generation'],time()-86400*$p['grace']);
    while($row=$q->fetch_assoc()){
        $id=(int)$row['oid'];
        $key='rotate_order_'.$id;
        if(!eqSql('SELECT GET_LOCK(?,0)',$key)->fetch_row()[0])continue;
        try{
            eqSql('UPDATE trash_watch SET next_try=? WHERE oid=?',time()+120,$id);
            tqProcess($id,$p);
        }catch(Throwable $e){
            error_log('Trash worker #'.$id.': '.$e->getCode().' line '.$e->getLine());
        }finally{eqSql('SELECT RELEASE_LOCK(?)',$key);}
        if(microtime(true)>=$until)break;
    }
}

function tqOwnsWarning($id){
    $w=eqSql("SELECT w.phase,w.notice,w.ended,p.enabled,p.grace,r.tick
        FROM trash_watch w JOIN expiry_policy p ON p.id=2 JOIN expiry_runtime r ON r.id=2 WHERE w.oid=?",$id)->fetch_assoc();
    if(!$w)return false;
    if(in_array($w['phase'],['checking','archived'],true))return true;
    if(!$w['enabled'] || $w['tick']<time()-180 || $w['notice'])return false;
    if($w['phase']==='live'){
        $health=eqSql("SELECT h.stamp,h.failed,h.missing FROM orders_list o JOIN expiry_health h ON h.sid=o.server_id
            JOIN expiry_policy p ON p.id=2 AND p.generation=h.generation WHERE o.id=?",$id)->fetch_assoc();
        return $health && !$health['failed'] && !$health['missing'] && $health['stamp']>=time()-180;
    }
    return $w['phase']==='queued' && time()<=$w['ended']+86400*$w['grace']+300;
}
