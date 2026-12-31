<?php
require_once __DIR__.'/trashQueue.php';
// Independent state: never import the previous expired index or old enable flag.
function eqSql($sql,...$args){
    global $connection;
    $s=$connection->prepare($sql);
    if(!$s || !$s->execute($args))throw new RuntimeException('Expiry storage failure');
    return $s->field_count?$s->get_result():$s->affected_rows;
}
function v2raystore_warn_ensure_notification_columns(){
    global $connection;
    $columns = [
        'notif_msg_id' => "ALTER TABLE `orders_list` ADD `notif_msg_id` int(20) NOT NULL DEFAULT 0 AFTER `notif`",
        'notif_kind' => "ALTER TABLE `orders_list` ADD `notif_kind` varchar(40) NOT NULL DEFAULT '' AFTER `notif_msg_id`"
    ];
    foreach($columns as $column => $alter){
        $exists = @($connection->query("SHOW COLUMNS FROM `orders_list` LIKE '$column'"));
        if(!$exists || $exists->num_rows == 0) @($connection->query($alter));
    }
}

function eqInit(){
    global $connection;
    if(v2raystore_schemaPatchDone('EXPIRY_DUAL_V1'))return;
    foreach([
    "CREATE TABLE IF NOT EXISTS expiry_runtime (id INT PRIMARY KEY,started BIGINT NOT NULL,tick BIGINT DEFAULT 0) ENGINE=InnoDB",
    "INSERT IGNORE INTO expiry_runtime(id,started) VALUES(1,UNIX_TIMESTAMP())",
    "CREATE TABLE IF NOT EXISTS expiry_health (sid INT PRIMARY KEY,generation BIGINT,stamp BIGINT,checked INT,missing INT,failed INT,fallback_id BIGINT DEFAULT 0) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS expiry_policy (id INT PRIMARY KEY, enabled TINYINT DEFAULT 0, grace INT DEFAULT 7, generation BIGINT DEFAULT 0, scan_id BIGINT DEFAULT 0) ENGINE=InnoDB",
    "INSERT IGNORE INTO expiry_policy(id) VALUES(1)",
    "INSERT IGNORE INTO expiry_policy(id,grace,generation) VALUES(2,0,1000000000)",
    "INSERT IGNORE INTO expiry_runtime(id,started) VALUES(2,UNIX_TIMESTAMP())",
    "CREATE TABLE IF NOT EXISTS expiry_watch (oid BIGINT PRIMARY KEY, fingerprint CHAR(64),generation BIGINT,phase VARCHAR(16),ended BIGINT,reason VARCHAR(20),quota BIGINT,expiry BIGINT,used BIGINT,mail TEXT,notice TEXT,next_try BIGINT DEFAULT 0,INDEX(phase,ended)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS trash_watch LIKE expiry_watch",
    "CREATE TABLE IF NOT EXISTS expiry_outbox (id BIGINT AUTO_INCREMENT PRIMARY KEY,body TEXT,due BIGINT DEFAULT 0,INDEX(due)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ] as $sql)if(!$connection->query($sql))throw new RuntimeException('Expiry schema failure');
    v2raystore_warn_ensure_notification_columns();
    v2raystore_markSchemaPatchDone('EXPIRY_DUAL_V1');
}
function eqPolicy($id=1){return eqSql('SELECT p.*,r.started,r.tick FROM expiry_policy p JOIN expiry_runtime r ON r.id=p.id WHERE p.id=?',$id)->fetch_assoc();}
function eqDate($t){return $t>0?jdate('Y/m/d H:i:s',$t,'','Asia/Tehran'):'نامحدود';}
function eqReason($r){return ['both'=>'اتمام حجم و زمان','time'=>'اتمام زمان','volume'=>'اتمام حجم'][$r]??'نامشخص';}
function eqClock($v,$now){
    $time=$v['expiry']>0 && $v['expiry']<=$now;
    $vol=$v['quota']>0 && $v['used']>=$v['quota'];
    return $time?($vol?'both':'time'):($vol?'volume':'');
}
function eqMenuPage($page=0,$outside=false){
    $p=eqPolicy();$on=$p['enabled'];$days=(int)$p['grace'];
    $join=" FROM expiry_watch w JOIN orders_list o ON o.id=w.oid WHERE o.status=1 AND ";
    $queued=$join."w.phase IN ('queued','checking')";
    $excluded=$join."w.phase='excluded' AND w.generation=".(int)$p['generation'];
    $count=(int)eqSql('SELECT COUNT(*)'.$queued)->fetch_row()[0];
    $old=(int)eqSql('SELECT COUNT(*)'.$excluded)->fetch_row()[0];
    $n=$outside?$old:$count;
    $last=max(0,(int)ceil($n/5)-1);$page=min($last,max(0,$page));$off=$page*5;
    $text="<b>🗑 حذف خودکار کانفیگ</b>\n".($on?'🟢 فعال':'🔴 غیرفعال')." • مهلت: $days روز از اتمام";
    if(!$on)$text.="\nپایش و حذف متوقف است. موارد صف حفظ شده‌اند.";
    else{
        $text.="\nشروع پایش این دوره: ".eqDate($p['started']);
        $age=time()-max($p['started'],$p['tick']);
        if($age>180)$text.="\n⚠️ پایش اجرا نشده یا متوقف است. کرون cleanOldConfigsWorker.php را بررسی کنید.";
        elseif(!$p['tick'])$text.="\n⏳ در انتظار اولین اجرای پایش";
        else $text.="\nآخرین اجرای پایش: ".eqDate($p['tick']);
        $h=eqSql("SELECT COUNT(*) total,COUNT(h.sid) scanned,SUM(h.checked) seen,SUM(h.missing) missing,
            GROUP_CONCAT(IF(h.failed=1,s.id,NULL)) failed,MIN(h.stamp) oldest
            FROM server_config s LEFT JOIN expiry_health h ON h.sid=s.id AND h.generation=?
            WHERE s.type='sanaei_new' AND EXISTS(SELECT 1 FROM orders_list o WHERE o.server_id=s.id AND o.status=1)",$p['generation'])->fetch_assoc();
        if(!$h['total'])$text.="\nسفارش فعال روی سرور 3x-ui جدید پیدا نشد.";
        else{
            $text.="\nسرورهای بررسی‌شده: ".$h['scanned']." از ".$h['total']." • کانفیگ‌های شناسایی‌شده: ".(int)$h['seen'];
            if($h['failed'])$text.="\n⚠️ خطای دریافت یا پردازش اطلاعات سرور: ".substr($h['failed'],0,100);
            if($h['missing'])$text.="\n⚠️ شناسه یا اطلاعات مصرف نامعتبر: ".$h['missing'];
            if($h['oldest'] && $h['oldest']<time()-300)$text.="\n⚠️ اطلاعات بعضی سرورها به‌روز نیست.";
        }
    }
    $text.=$outside?"\n\n<b>خارج از صف حذف: $old</b>\nاتمام قبل از پایش بوده یا زمان آن تأیید نشده است. این موارد حذف نمی‌شوند.":"\n\n<b>در صف حذف: $count</b> • خارج از صف: $old\nتغییر مهلت برای کل صف اعمال می‌شود.";
    $q=eqSql("SELECT w.*,o.remark".($outside?$excluded:$queued)." ORDER BY ended,oid LIMIT 5 OFFSET $off");
    while($w=$q->fetch_assoc()){
        $text.="\n\n🔹 <code>".v2raystore_h($w['mail']?:$w['remark'])."</code> • #".$w['oid']."\n".eqReason($w['reason']);
        if(!$outside)$text.=" • ".eqDate($w['ended'])."\n".($w['phase']==='checking'?'در انتظار تأیید حذف پنل':'موعد حذف: '.eqDate($w['ended']+$days*86400));
        elseif($w['expiry']>0)$text.=" • انقضا: ".eqDate($w['expiry']);
    }
    $rows=[];
    if(!$outside)$rows[]=[['text'=>$on?'🔴 غیرفعال کردن':'🟢 فعال کردن','callback_data'=>'cleanOldConfigsSwitch'.($on?0:1),'style'=>$on?'danger':'success'],['text'=>'⏱ تغییر مهلت','callback_data'=>'cleanOldConfigsSetDays']];
    if(!$outside){
        $trash=eqPolicy(2);
        $rows[]=[['text'=>'♻️ حذف با سطل زباله • '.($trash['enabled']?'🟢 فعال':'خاموش'),'callback_data'=>'cleanOldConfigsTrash']];
        if($trash['enabled'])$text.="\n♻️ حالت سطل زباله فعال است. روشن کردن حذف قبلی، انتقال به سطل را متوقف می‌کند.";
    }
    $prefix=$outside?'cleanOldConfigsExcluded':'cleanOldConfigsPage';
    $nav=[];
    if($page)$nav[]=['text'=>'صفحه قبل','callback_data'=>$prefix.($page-1)];
    if($page<$last)$nav[]=['text'=>'صفحه بعد','callback_data'=>$prefix.($page+1)];
    if($nav)$rows[]=$nav;
    if(!$outside && $old)$rows[]=[['text'=>"🔎 خارج از صف حذف ($old)",'callback_data'=>'cleanOldConfigsExcluded0']];
    $rows[]=[['text'=>'🔄 تازه‌سازی','callback_data'=>$prefix.$page],['text'=>'⬅️ بازگشت','callback_data'=>$outside?'cleanOldConfigsMenu':'adminConfigsMenu']];
    return [$text,json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE)];
}
function eqSwitch($on,$mode=1){
    global $connection;
    $connection->begin_transaction();
    try{
        eqSql('SELECT id FROM expiry_policy WHERE id IN (1,2) ORDER BY id FOR UPDATE');
        if($on)eqSql('UPDATE expiry_policy SET enabled=0,generation=generation+1 WHERE id=? AND enabled=1',3-$mode);
        if(eqSql('UPDATE expiry_policy SET enabled=?,generation=generation+1,scan_id=0 WHERE id=? AND enabled<>?',$on,$mode,$on)){
            eqSql('UPDATE expiry_runtime SET started=?,tick=0 WHERE id=?',time(),$mode);
        }
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function eqAck(){
    global $callbackId;
    if(empty($callbackId))return;
    if(defined('V2RAYSTORE_ORDER_WEBHOOK') && PHP_SAPI!=='cli' && !headers_sent()){
        header('Content-Type: application/json');
        echo json_encode(['method'=>'answerCallbackQuery','callback_query_id'=>(string)$callbackId]);
    }else bot('answerCallbackQuery',['callback_query_id'=>$callbackId,'_timeout'=>3]);
}
function expiryMenu($cb,$text,$step,$mid){
    if(str_starts_with((string)$cb,'cleanOldConfigsTrash') || (!$cb && $step==='cleanOldConfigsTrashDays'))return tqMenu($cb,$text,$mid);
    $input=$step==='cleanOldConfigsSetDays' && !$cb;
    if(!$input && !str_starts_with((string)$cb,'cleanOldConfigs'))return false;
    eqInit();$page=0;$outside=false;
    if($input){
        $n=strtr(trim($text),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
        if(!preg_match('/^[1-9][0-9]{0,3}$/D',$n)||$n>3650){sendMessage('عدد صحیح بین ۱ تا ۳۶۵۰ بفرستید.',eqCancel());return true;}
        eqSql('UPDATE expiry_policy SET grace=? WHERE id=1',$n);
    }elseif($cb==='cleanOldConfigsSetDays'){
        setUser('cleanOldConfigsSetDays');
        sendMessage('چند روز بعد از اتمام حذف شود؟ عدد ۱ تا ۳۶۵۰ بفرستید. با کاهش مهلت، موارد سررسیدشده در اجرای بعدی حذف می‌شوند.',eqCancel());eqAck();return true;
    }elseif(preg_match('/^cleanOldConfigsSwitch([01])$/D',$cb,$m)){
        eqSwitch((int)$m[1]);
    }elseif(preg_match('/^cleanOldConfigsExcluded([0-9]+)$/D',$cb,$m)){
        $outside=true;$page=(int)$m[1];
    }elseif(preg_match('/^cleanOldConfigsPage(\d+)$/D',$cb,$m))$page=(int)$m[1];
    setUser();[$msg,$keys]=eqMenuPage($page,$outside);
    if($input)sendMessage($msg,$keys,'HTML');else{
        $result=editText($mid,$msg,$keys,'HTML');
        if(empty($result->ok) && !str_contains(strtolower($result->description??''),'not modified'))sendMessage($msg,$keys,'HTML');
        eqAck();
    }
    return true;
}
function eqCancel(){return json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو','callback_data'=>'cleanOldConfigsMenu','style'=>'danger']]]]);}
function eqFingerprint($o,$server){
    return hash('sha256',json_encode([$o['server_id'],$server['panel_url'],$o['userid'],$o['uuid'],$o['token'],$o['date']]));
}
function eqMatch($o,$c){
    $id=(string)$o['uuid'];
    return $id!=='' && $id!=='0' && in_array($id,[$c['uuid']??null,$c['password']??null],true);
}
// Both the list and the single-client API are authoritative only with a
// credential match. Never treat a missing quota or usage as unlimited.
function eqNumber($value){
    if(is_int($value))return $value;
    if(!is_string($value)||!preg_match('/^-?[0-9]+$/D',$value))return null;
    return (string)(int)$value===$value?(int)$value:null;
}
function eqValues($d){
    $c=$d['client']??$d;
    if(!is_array($c)||empty($c['email']))return null;
    $quota=eqNumber($c['totalGB']??$c['total_gb']??null);
    $expiry=eqNumber($c['expiryTime']??$c['expiry_time']??null);
    $used=eqNumber($d['usedTraffic']??$d['used_traffic']??null);
    if($used===null){
        $t=$d['traffic']??null;
        $up=eqNumber($t['up']??null);$down=eqNumber($t['down']??null);
        if($up===null||$down===null||$up<0||$down<0||($t['email']??$c['email'])!==$c['email'])return null;
        $used=$up+$down;
    }
    if($quota===null||$expiry===null||$quota<0||$used<0||!is_int($used))return null;
    return ['quota'=>$quota,'used'=>$used,'expiry'=>v2raystore_panelExpiryToSeconds($expiry),
        'mail'=>$c['email'],'created'=>v2raystore_panelExpiryToSeconds(eqNumber($c['createdAt']??null)),
        'seen'=>v2raystore_panelExpiryToSeconds($d['traffic']['lastOnline']??$d['lastOnline']??0),
        'hasTraffic'=>isset($d['traffic']['up'],$d['traffic']['down']),'enabled'=>$c['enable']??null];
}
function eqIndex($server,&$list=null){
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list');
    if(($r['success']??false)!==true || !is_array($r['obj']??null)||!array_is_list($r['obj']))return null;
    $list=$r;
    $index=[];$names=[];$ambiguous=[];
    foreach($r['obj'] as $row){
        $c=$row['client']??$row;
        if(!is_array($c)||empty($c['email'])||isset($names[$c['email']]))return null;
        $names[$c['email']]=true;
        $v=eqValues($row)??['mail'=>$c['email']];
        foreach(array_unique([$c['uuid']??'',$c['password']??'']) as $id){
            if($id===''||$id==='0'||!is_string($id))continue;
            // Do not let a unique UUID mask a password shared with another client.
            if(isset($index[$id])){
                $ambiguous[$index[$id]['mail']]=true;
                $ambiguous[$c['email']]=true;
            }else $index[$id]=$v;
        }
    }
    if($ambiguous)foreach($index as $id=>$v)if(isset($ambiguous[$v['mail']]))$index[$id]=false;
    return $index;
}
function eqRead($o,$server,$mail){
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/get/'.rawurlencode($mail));
    $d=$r['obj']??[];$c=$d['client']??[];
    if(($r['success']??false)!==true || ($c['email']??null)!==$mail || !eqMatch($o,$c))return null;
    return eqValues($d);
}
function eqObserve($old,$v,$now,$generation,$started=0){
    $reason=eqClock($v,$now);
    if(!$reason)return ['live',0,''];
    $phase=$old['phase']??'';
    $queued=$phase==='queued';
    $armed=$phase==='live' && (int)$old['generation']===$generation;
    // First read after activation: an exact new deadline or a newly created
    // client is evidence. A previously depleted client is never backfilled.
    $new=$started>0 && ($v['created']??0)>$started && $v['created']<=$now && (!$v['expiry'] || $v['expiry']>$started);
    $recent=$started>0 && $reason==='time' && $v['expiry']>$started;
    if(!$armed && !$queued && ($phase==='excluded'||(!$new&&!$recent)))return ['excluded',0,$reason];
    $changed=$queued && ($old['quota']!=$v['quota']||$old['expiry']!=$v['expiry']||$v['used']<$old['used']);
    $ended=$queued&&!$changed?(int)$old['ended']:$now;
    if(!$queued && $reason==='time' && ($recent || ($armed && $old['expiry']==$v['expiry'])))$ended=$v['expiry'];
    return ['queued',$ended,$reason];
}
function eqReport($o,$v,$w,$now){
    $left=max(0,$v['quota']-$v['used']);
    $volume=$v['quota']?number_format($left/1073741824,3).' گیگ ('.$left.' بایت)':'نامحدود';
    $days=$v['expiry']?max(0,(int)ceil(($v['expiry']-$now)/86400)).' روز':'نامحدود';
    return "🗑 <b>حذف خودکار کانفیگ</b>\nسرویس: <code>".v2raystore_h($v['mail'])."</code>\nشناسه سفارش: ".$o['id']." • سرور: ".$o['server_id']."\nکاربر: <code>".$o['userid']."</code>\nدلیل: ".eqReason($w['reason'])."\nاتمام: ".eqDate($w['ended'])."\nانقضا: ".eqDate($v['expiry'])."\nزمان باقی‌مانده: $days\nحجم باقی‌مانده: $volume\nحذف: ".eqDate($now);
}
function eqFinish($o,$server,$w,$trash=false){
    global $connection;
    // Never equate a failed detail request with confirmed absence.
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list');
    if(($r['success']??false)!==true||!is_array($r['obj']??null)||!array_is_list($r['obj']))return;
    foreach($r['obj'] as $row){
        $c=$row['client']??$row;
        if(empty($c['email']) || $c['email']===$w['mail'] || eqMatch($o,$c))return;
    }
    $archived=v2trashRead($server,$o,$w['mail']);
    if($archived!==false){
        $due=$archived?max(time()+60,intdiv($archived['until'],1000)+2):time()+600;
        if($trash)eqSql('UPDATE trash_watch SET next_try=? WHERE oid=?',$due,$o['id']);
        else eqSql("UPDATE expiry_watch SET next_try=? WHERE oid=? AND phase='checking'",$due,$o['id']);
        return;
    }
    if($trash && !tqRunning($server,true))return;
    $connection->begin_transaction();
    try{
        if(eqSql('DELETE FROM orders_list WHERE id=? AND userid=? AND server_id=? AND BINARY uuid=? AND status=1',$o['id'],$o['userid'],$o['server_id'],$o['uuid'])!==1)throw new RuntimeException();
        if($o['inbound_id']>0)eqSql('UPDATE server_plans SET acount=acount+1 WHERE id=?',$o['fileid']);
        else eqSql('UPDATE server_info SET ucount=ucount+1 WHERE id=?',$o['server_id']);
        eqSql('INSERT INTO expiry_outbox(body) VALUES(?)',$w['notice']);
        eqSql('DELETE FROM expiry_watch WHERE oid=?',$o['id']);
        eqSql('DELETE FROM trash_watch WHERE oid=?',$o['id']);
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
    if((int)$o['amount']>0 && empty($o['agent_bought'])){
        try{eqSql('INSERT INTO desk_expired(uid,ended) VALUES(?,?) ON DUPLICATE KEY UPDATE ended=GREATEST(ended,VALUES(ended))',$o['userid'],$w['ended']?:time());}
        catch(Throwable $e){error_log('Expired customer summary unavailable');}
    }
}
function eqDeleteIfDue($id,$p){
    $w=eqSql('SELECT * FROM expiry_watch WHERE oid=?',$id)->fetch_assoc();
    $o=eqSql('SELECT o.*,sp.price plan_price FROM orders_list o LEFT JOIN server_plans sp ON sp.id=o.fileid WHERE o.id=?',$id)->fetch_assoc();
    if(!$w||!$o||$o['status']!=1||!in_array($w['phase'],['checking','queued'],true))return;
    if(eqTest($o) && v2raystore_getTestAccountAutoDeleteState()!=='on')return;
    $server=v2raystore_orderServerConfig($o['server_id']);
    if(($server['type']??'')!=='sanaei_new'||eqFingerprint($o,$server)!==$w['fingerprint'])return;
    if(eqSql('SELECT COUNT(*) FROM orders_list WHERE server_id=? AND BINARY uuid=? AND status=1',$o['server_id'],$o['uuid'])->fetch_row()[0]!=1)return;
    if($w['phase']==='checking'){
        $again=eqRead($o,$server,$w['mail']);
        if(!$again){eqFinish($o,$server,$w);return;}
        if(!eqClock($again,time())||$again['quota']!=$w['quota']||$again['expiry']!=$w['expiry']||$again['used']<$w['used']){
            eqSql('DELETE FROM expiry_watch WHERE oid=?',$id);
        }else eqSql("UPDATE expiry_watch SET phase='queued',next_try=? WHERE oid=?",time()+300,$id);
        return;
    }
    if($w['generation']!=$p['generation'] || !$w['ended'])return;
    $index=eqIndex($server);
    if(($index[$o['uuid']]['mail']??'')!==$w['mail'])return;
    $keys=eqSql('SELECT uuid FROM orders_list WHERE server_id=? AND status=1 AND id<>?',$o['server_id'],$id);
    while($other=$keys->fetch_assoc()){
        if(($index[$other['uuid']]['mail']??null)===$w['mail'])return;
    }
    $fresh=eqRead($o,$server,$w['mail']);
    if(!$fresh||$fresh['quota']!=$w['quota']||$fresh['expiry']!=$w['expiry']||$fresh['used']<$w['used']||eqClock($fresh,time())!==$w['reason'])return;
    $current=v2safeOrder($id);
    if(!$current||$current['status']!=1||eqFingerprint($current,$server)!==$w['fingerprint'])return;
    $w['notice']=eqReport($o,$fresh,$w,time());
    // Atomically recheck the switch and current grace just before the POST.
    if(eqSql("UPDATE expiry_watch w JOIN expiry_policy p ON p.id=1 SET w.phase='checking',w.notice=?,w.next_try=?
        WHERE w.oid=? AND w.phase='queued' AND p.enabled=1 AND p.generation=? AND w.ended+86400*p.grace<=?",
        $w['notice'],time()+120,$id,$p['generation'],time())!==1)return;
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/del/'.rawurlencode($fresh['mail']),'POST');
    if(($r['success']??null)===false){
        eqSql("UPDATE expiry_watch SET phase='queued',next_try=? WHERE oid=?",time()+300,$id);return;
    }
    eqFinish($o,$server,$w);
}
function eqFlush(){
    $q=eqSql('SELECT * FROM expiry_outbox WHERE due<=? ORDER BY id LIMIT 5',time());
    if(!$q->num_rows)return;
    $chat=v2raystore_getIncomeReportChatId();if(!$chat)return;
    while($row=$q->fetch_assoc()){
        $payload=['chat_id'=>$chat,'text'=>$row['body'],'parse_mode'=>'HTML'];
        $topic=(int)(v2raystore_reportTopicStore(true)['cleanup']??0);
        if($topic>0 && v2raystore_reportTopicEnabled('cleanup'))$payload['message_thread_id']=$topic;
        $res=bot('sendMessage',$payload);
        if(isset($payload['message_thread_id'])&&($res->error_code??0)==400){
            unset($payload['message_thread_id']);$res=bot('sendMessage',$payload);
        }
        if(!empty($res->ok))eqSql('DELETE FROM expiry_outbox WHERE id=?',$row['id']);
        else eqSql('UPDATE expiry_outbox SET due=? WHERE id=?',time()+max(300,(int)($res->parameters->retry_after??0)),$row['id']);
    }
}
// Do not lock customer orders during routine scans. Only due deletions
// need the same per-order mutex as renewal; skip busy orders immediately.
function eqDue($id,$p){
    $key='rotate_order_'.(int)$id;
    if(!eqSql('SELECT GET_LOCK(?,0)',$key)->fetch_row()[0])return;
    try{eqDeleteIfDue($id,$p);}finally{eqSql('SELECT RELEASE_LOCK(?)',$key);}
}
function eqStoreBatch(&$records,$table){
    if(!$records)return;
    $sql="INSERT INTO $table(oid,fingerprint,generation,phase,ended,reason,quota,expiry,used,mail) VALUES ".
        implode(',',array_fill(0,count($records),'(?,?,?,?,?,?,?,?,?,?)')).
        " ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint),generation=VALUES(generation),
        phase=VALUES(phase),ended=VALUES(ended),reason=VALUES(reason),quota=VALUES(quota),
        expiry=VALUES(expiry),used=VALUES(used),mail=VALUES(mail),notice=NULL,next_try=0";
    eqSql($sql,...array_merge(...$records));
    $records=[];
}
function eqTest($o){
    return (int)$o['amount']<=0 && empty($o['agent_bought']) && (int)($o['plan_price']??0)===0;
}
function eqScanServer($server,$p,$until){
    $trash=$p['id']==2;
    $table=$trash?'trash_watch':'expiry_watch';
    $sid=$server['id'];$gen=(int)$p['generation'];
    $allowTests=v2raystore_getTestAccountAutoDeleteState()==='on';
    if($trash)tqSyncStatus($server);
    $index=eqIndex($server);
    if($index===null)return [0,0,1,0];
    if(eqPolicy($p['id'])['generation']!=$gen)return [0,0,0,0];
    $q=eqSql("SELECT o.id,o.server_id,o.userid,o.uuid,o.token,o.date,o.amount,o.agent_bought,sp.price plan_price,
        w.fingerprint,w.generation,w.phase,w.ended,w.reason,w.quota,w.expiry,w.used,w.mail,w.next_try
        FROM orders_list o LEFT JOIN server_plans sp ON sp.id=o.fileid LEFT JOIN $table w ON w.oid=o.id
        WHERE o.server_id=? AND o.status=1 ORDER BY o.id",$sid);
    $batch=[];$seen=0;$missing=0;$reads=0;$cursor=0;$now=time();
    $previous=(int)($server['fallback_id']??0);
    $duplicates=[];
    while($o=$q->fetch_assoc()){
        $mail=$index[$o['uuid']]['mail']??null;
        if($mail!==null)$duplicates[$mail]=isset($duplicates[$mail]);
    }
    if($q->num_rows)$q->data_seek(0);
    while($o=$q->fetch_assoc()){
        $id=(int)$o['id'];
        if($trash && in_array($o['phase'],['checking','archived'],true)){
            $v=$index[$o['uuid']]??null;
            if(!$v || !empty($duplicates[$v['mail']]) || $o['fingerprint']!==eqFingerprint($o,$server))continue;
            // A restored, still exhausted client must first become live again.
            // Use the existing bulk list; no per-client requests or notifications.
            $reason=isset($v['used'])?eqClock($v,$now):'unknown';
            $batch[]=[$id,$o['fingerprint'],$gen,$reason?'excluded':'live',0,$reason,
                $v['quota']??$o['quota'],$v['expiry']??$o['expiry'],$v['used']??$o['used'],$v['mail']];
            if(count($batch)>=100)eqStoreBatch($batch,$table);
            $seen++;
            continue;
        }
        if($trash && !$p['enabled'])continue;
        if(!$allowTests && eqTest($o)){
            if($o['phase'] && $o['phase']!=='checking')eqSql("DELETE FROM $table WHERE oid=?",$id);
            continue;
        }
        $v=$index[$o['uuid']]??null;
        if(!$v||$duplicates[$v['mail']]){$missing++;continue;}
        // Some panel builds omit traffic for unused clients. Bound detail
        // reads and advance a per-server cursor so slow records cannot starve others.
        if(!isset($v['used'])){
            if($id<=$previous || $reads>=3 || microtime(true)>=$until){$missing++;continue;}
            $reads++;$cursor=$id;
            $v=eqRead($o,$server,$v['mail']);
            if(!$v){$missing++;continue;}
        }
        $seen++;
        $fp=eqFingerprint($o,$server);
        $w=$fp===$o['fingerprint']?$o:null;
        if(($w['phase']??'')==='checking')continue;
        [$phase,$ended,$why]=eqObserve($w,$v,$now,$gen,(int)$p['started']);
        // Live byte counts change constantly. Persist transitions and limits,
        // not every packet. Queued usage is kept to detect traffic resets.
        if($w && $w['generation']==$gen && $phase===$w['phase'] && $ended==$w['ended']
            && $why===$w['reason'] && $w['mail']===$v['mail'] && $w['quota']==$v['quota']
            && $w['expiry']==$v['expiry'] && ($phase!=='queued'||$v['used']==$w['used']))continue;
        $batch[]=[$id,$fp,$gen,$phase,$ended,$why,$v['quota'],$v['expiry'],$v['used'],$v['mail']];
        if(count($batch)>=100)eqStoreBatch($batch,$table);
    }
    eqStoreBatch($batch,$table);
    return [$seen,$missing,0,$reads>=3||microtime(true)>=$until?$cursor:0];
}
function eqScan($p,$until){
    $table=$p['id']==2?'trash_watch':'expiry_watch';
    $gen=$p['generation'];
    eqSql('UPDATE expiry_runtime r JOIN expiry_policy p ON p.id=r.id SET r.tick=? WHERE p.id=? AND p.generation=?',time(),$p['id'],$gen);
    eqSql("DELETE w FROM $table w LEFT JOIN orders_list o ON o.id=w.oid WHERE o.id IS NULL OR o.status<>1");
    $onlyArchived=$p['id']==2 && !$p['enabled'];
    $filter=$onlyArchived?" AND EXISTS(SELECT 1 FROM trash_watch tw WHERE tw.oid=o.id AND tw.phase IN ('checking','archived'))":"";
    $servers=eqSql("SELECT s.*,h.fallback_id FROM server_config s
        LEFT JOIN expiry_health h ON h.sid=s.id AND h.generation=?
        WHERE s.type='sanaei_new' AND EXISTS(SELECT 1 FROM orders_list o WHERE o.server_id=s.id AND o.status=1 $filter)
        ORDER BY COALESCE(h.stamp,0),s.id",$gen);
    while($server=$servers->fetch_assoc()){
        if(eqPolicy($p['id'])['generation']!=$gen)return;
        try{[$seen,$missing,$failed,$cursor]=eqScanServer($server,$p,$until);}
        catch(Throwable $e){$seen=$missing=$cursor=0;$failed=1;}
        if(!$onlyArchived)eqSql("REPLACE INTO expiry_health(sid,generation,stamp,checked,missing,failed,fallback_id) VALUES(?,?,?,?,?,?,?)",
            $server['id'],$gen,time(),$seen,$missing,$failed,$cursor);
        if(microtime(true)>=$until)break;
    }
}
function expiryRun($fallback=false){
    $key='expiry:'.substr(hash('sha256',__DIR__),0,40);
    if(!eqSql('SELECT GET_LOCK(?,0)',$key)->fetch_row()[0])return;
    try{
        eqInit();$p=eqPolicy();
        $trash=eqPolicy(2);
        if(!$fallback || ($trash['enabled'] && $trash['tick']<=time()-90)){
            tqRun($trash);
        }
        if($fallback && (!$p['enabled'] || $p['tick']>time()-90))return;
        if($p['enabled']){
            $until=microtime(true)+15;
            eqScan($p,$until);
            // Fair rotation after a timeout, even if a panel is unreachable.
            $q=eqSql("SELECT w.oid FROM expiry_watch w JOIN orders_list o ON o.id=w.oid
                JOIN expiry_health h ON h.sid=o.server_id AND h.generation=? AND h.failed=0
                WHERE w.next_try<=? AND (w.phase='checking' OR (w.phase='queued' AND w.ended>0 AND w.ended<=?))
                ORDER BY w.next_try,w.ended,w.oid LIMIT 5",$p['generation'],time(),time()-86400*$p['grace']);
            while($row=$q->fetch_assoc()){
                if(eqPolicy()['generation']!=$p['generation'])break;
                eqSql("UPDATE expiry_watch SET next_try=? WHERE oid=?",time()+60,$row['oid']);
                try{eqDue($row['oid'],$p);}catch(Throwable $e){
                    eqSql("UPDATE expiry_watch SET next_try=? WHERE oid=?",time()+300,$row['oid']);
                }
                if(microtime(true)>=$until)break;
            }
        }
        eqFlush();
    }finally{eqSql('SELECT RELEASE_LOCK(?)',$key);}
}
