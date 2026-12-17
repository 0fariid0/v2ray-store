<?php
// Independent state: never import the previous expired index or old enable flag.
function eqSql($sql,...$args){
    global $connection;
    $s=$connection->prepare($sql);
    if(!$s || !$s->execute($args))throw new RuntimeException('Expiry storage failure');
    return $s->field_count?$s->get_result():$s->affected_rows;
}
function eqInit(){
    global $connection;
    foreach([
    "CREATE TABLE IF NOT EXISTS expiry_policy (id INT PRIMARY KEY, enabled TINYINT DEFAULT 0, grace INT DEFAULT 7, generation BIGINT DEFAULT 0, scan_id BIGINT DEFAULT 0) ENGINE=InnoDB",
    "INSERT IGNORE INTO expiry_policy(id) VALUES(1)",
    "CREATE TABLE IF NOT EXISTS expiry_watch (oid BIGINT PRIMARY KEY, fingerprint CHAR(64),generation BIGINT,phase VARCHAR(16),ended BIGINT,reason VARCHAR(20),quota BIGINT,expiry BIGINT,used BIGINT,mail TEXT,notice TEXT,next_try BIGINT DEFAULT 0,INDEX(phase,ended)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS expiry_outbox (id BIGINT AUTO_INCREMENT PRIMARY KEY,body TEXT,due BIGINT DEFAULT 0,INDEX(due)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ] as $sql)if(!$connection->query($sql))throw new RuntimeException('Expiry schema failure');
}
function eqPolicy(){return eqSql('SELECT * FROM expiry_policy WHERE id=1')->fetch_assoc();}
function eqDate($t){return $t>0?jdate('Y/m/d H:i:s',$t,'','Asia/Tehran'):'نامحدود';}
function eqReason($r){return ['both'=>'اتمام حجم و زمان','time'=>'اتمام زمان','volume'=>'اتمام حجم'][$r]??'نامشخص';}
function eqClock($v,$now){
    $time=$v['expiry']>0 && $v['expiry']<=$now;
    $vol=$v['quota']>0 && $v['used']>=$v['quota'];
    return $time?($vol?'both':'time'):($vol?'volume':'');
}
function eqMenuPage($page=0){
    $p=eqPolicy();$on=$p['enabled'];$days=(int)$p['grace'];
    $where=" FROM expiry_watch w JOIN orders_list o ON o.id=w.oid WHERE w.phase IN ('queued','checking') AND o.status=1";
    $n=(int)eqSql('SELECT COUNT(*)'.$where)->fetch_row()[0];
    $last=max(0,(int)ceil($n/5)-1);$page=min($last,max(0,$page));$off=$page*5;
    $text="<b>🗑 حذف خودکار کانفیگ</b>\n".($on?'🟢 فعال':'🔴 غیرفعال')." • مهلت: $days روز از اتمام\nتغییر مهلت برای کل صف اعمال می‌شود. فقط سرویس‌هایی که بعد از شروع پایش تمام شوند وارد صف می‌شوند.\n\n<b>در صف: $n</b>";
    $q=eqSql("SELECT w.*,o.remark".$where." ORDER BY ended,oid LIMIT 5 OFFSET $off");
    while($w=$q->fetch_assoc()){
        $text.="\n\n🔹 <code>".v2raystore_h($w['remark'])."</code> • #".$w['oid']."\n".eqReason($w['reason'])." • ".eqDate($w['ended'])."\n".($w['phase']==='checking'?'در انتظار تأیید حذف پنل':'موعد حذف: '.eqDate($w['ended']+$days*86400));
    }
    $rows=[[['text'=>$on?'🔴 غیرفعال کردن':'🟢 فعال کردن','callback_data'=>'cleanOldConfigsSwitch'.($on?0:1),'style'=>$on?'danger':'success'],['text'=>'⏱ تغییر مهلت','callback_data'=>'cleanOldConfigsSetDays']]];
    $nav=[];
    if($page)$nav[]=['text'=>'صفحه قبل','callback_data'=>'cleanOldConfigsPage'.($page-1)];
    if($page<$last)$nav[]=['text'=>'صفحه بعد','callback_data'=>'cleanOldConfigsPage'.($page+1)];
    if($nav)$rows[]=$nav;
    $rows[]=[['text'=>'🔄 تازه‌سازی','callback_data'=>'cleanOldConfigsPage'.$page],['text'=>'⬅️ بازگشت','callback_data'=>'adminConfigsMenu']];
    return [$text,json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE)];
}
function expiryMenu($cb,$text,$step,$mid){
    $input=$step==='cleanOldConfigsSetDays' && !$cb;
    if(!$input && !str_starts_with((string)$cb,'cleanOldConfigs'))return false;
    eqInit();$page=0;
    if($input){
        $n=strtr(trim($text),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),range(0,9)));
        if(!preg_match('/^[1-9][0-9]{0,3}$/D',$n)||$n>3650){sendMessage('عدد صحیح بین ۱ تا ۳۶۵۰ بفرستید.',eqCancel());return true;}
        eqSql('UPDATE expiry_policy SET grace=? WHERE id=1',$n);
    }elseif($cb==='cleanOldConfigsSetDays'){
        setUser('cleanOldConfigsSetDays');
        sendMessage('چند روز بعد از اتمام حذف شود؟ عدد ۱ تا ۳۶۵۰ بفرستید. با کاهش مهلت، موارد سررسیدشده در اجرای بعدی حذف می‌شوند.',eqCancel());return true;
    }elseif(preg_match('/^cleanOldConfigsSwitch([01])$/D',$cb,$m)){
        eqSql('UPDATE expiry_policy SET enabled=?,generation=generation+1,scan_id=0 WHERE id=1 AND enabled<>?',$m[1],$m[1]);
    }elseif(preg_match('/^cleanOldConfigsPage(\d+)$/D',$cb,$m))$page=(int)$m[1];
    setUser();[$msg,$keys]=eqMenuPage($page);
    if($input)sendMessage($msg,$keys,'HTML');else editText($mid,$msg,$keys,'HTML');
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
function eqRead($o,$server,$mail){
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/get/'.rawurlencode($mail));
    $d=$r['obj']??[];$c=$d['client']??[];
    if(($r['success']??false)!==true || ($c['email']??null)!==$mail || !eqMatch($o,$c))return null;
    $quota=$c['totalGB']??null;$used=$d['usedTraffic']??null;$expiry=$c['expiryTime']??null;
    foreach([$quota,$used,$expiry] as $x)if(!is_int($x)&&!(is_string($x)&&preg_match('/^-?[0-9]+$/D',$x)))return null;
    if($used<0||$quota<0)return null;
    return ['quota'=>(int)$quota,'used'=>(int)$used,'expiry'=>v2raystore_panelExpiryToSeconds($expiry),'mail'=>$mail];
}
function eqObserve($old,$v,$now,$generation){
    $reason=eqClock($v,$now);
    if(!$reason)return ['live',0,''];
    $phase=$old['phase']??'';
    $queued=$phase==='queued';
    $armed=$phase==='live' && (int)$old['generation']===$generation;
    if(!$armed && !$queued)return ['excluded',0,''];
    $changed=$queued && ($old['quota']!=$v['quota']||$old['expiry']!=$v['expiry']||$v['used']<$old['used']);
    $ended=$queued&&!$changed?(int)$old['ended']:$now;
    if(!$queued && $reason==='time' && $old['expiry']==$v['expiry'])$ended=$v['expiry'];
    return ['queued',$ended,$reason];
}
function eqReport($o,$v,$w,$now){
    $left=max(0,$v['quota']-$v['used']);
    $volume=$v['quota']?number_format($left/1073741824,3).' گیگ ('.$left.' بایت)':'نامحدود';
    $days=$v['expiry']?max(0,(int)ceil(($v['expiry']-$now)/86400)).' روز':'نامحدود';
    return "🗑 <b>حذف خودکار کانفیگ</b>\nسرویس: <code>".v2raystore_h($v['mail'])."</code>\nشناسه سفارش: ".$o['id']." • سرور: ".$o['server_id']."\nکاربر: <code>".$o['userid']."</code>\nدلیل: ".eqReason($w['reason'])."\nاتمام: ".eqDate($w['ended'])."\nانقضا: ".eqDate($v['expiry'])."\nزمان باقی‌مانده: $days\nحجم باقی‌مانده: $volume\nحذف: ".eqDate($now);
}
function eqFinish($o,$server,$w){
    global $connection;
    // Never equate a failed detail request with confirmed absence.
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list');
    if(($r['success']??false)!==true||!is_array($r['obj']??null)||!array_is_list($r['obj']))return;
    foreach($r['obj'] as $row){
        $c=$row['client']??$row;
        if(empty($c['email']) || $c['email']===$w['mail'] || eqMatch($o,$c))return;
    }
    $connection->begin_transaction();
    try{
        if(eqSql('DELETE FROM orders_list WHERE id=? AND userid=? AND server_id=? AND BINARY uuid=? AND status=1',$o['id'],$o['userid'],$o['server_id'],$o['uuid'])!==1)throw new RuntimeException();
        if($o['inbound_id']>0)eqSql('UPDATE server_plans SET acount=acount+1 WHERE id=?',$o['fileid']);
        else eqSql('UPDATE server_info SET ucount=ucount+1 WHERE id=?',$o['server_id']);
        eqSql('INSERT INTO expiry_outbox(body) VALUES(?)',$w['notice']);
        eqSql('DELETE FROM expiry_watch WHERE oid=?',$o['id']);
        $connection->commit();
    }catch(Throwable $e){$connection->rollback();throw $e;}
}
function eqCheck($id){
    $lock=v2safeLock($id);if(!$lock)return;
    $p=eqPolicy();if(!$p['enabled'])return;
    $o=v2safeOrder($id);
    if(!$o||$o['status']!=1){eqSql('DELETE FROM expiry_watch WHERE oid=?',$id);return;}
    if((int)$o['amount']<=0 && v2raystore_getTestAccountAutoDeleteState()!=='on'){
        eqSql('DELETE FROM expiry_watch WHERE oid=?',$id);return;
    }
    $server=v2raystore_orderServerConfig($o['server_id']);
    if(($server['type']??'')!=='sanaei_new')return;
    $fp=eqFingerprint($o,$server);
    $w=eqSql('SELECT * FROM expiry_watch WHERE oid=?',$id)->fetch_assoc();
    if($w && $w['fingerprint']!==$fp){eqSql('DELETE FROM expiry_watch WHERE oid=?',$id);$w=null;}
    if(($w['phase']??'')==='checking'){
        if($w['next_try']<=time()){
            eqSql('UPDATE expiry_watch SET next_try=? WHERE oid=?',time()+300,$id);
            $again=eqRead($o,$server,$w['mail']);
            if($again){
                if(!eqClock($again,time()))eqSql('DELETE FROM expiry_watch WHERE oid=?',$id);
                elseif($again['quota']!=$w['quota']||$again['expiry']!=$w['expiry']||$again['used']<$w['used'])
                    eqSql('DELETE FROM expiry_watch WHERE oid=?',$id);
                else eqSql("UPDATE expiry_watch SET phase='queued' WHERE oid=?",$id);
            }else eqFinish($o,$server,$w);
        }
        return;
    }
    if(($w['next_try']??0)>time())return;
    $mail=$w['mail']??$o['remark'];if(!$mail)return;
    $v=eqRead($o,$server,$mail);
    if(!$v){
        $identity=v2id_resolve($o['server_id'],$o['uuid'],$o['remark'],null,$server);
        if(!$identity||$identity['email']===$mail)return;
        $v=eqRead($o,$server,$identity['email']);if(!$v)return;
    }
    $now=time();[$phase,$ended,$why]=eqObserve($w,$v,$now,(int)$p['generation']);
    eqSql('REPLACE INTO expiry_watch(oid,fingerprint,generation,phase,ended,reason,quota,expiry,used,mail) VALUES(?,?,?,?,?,?,?,?,?,?)',$id,$fp,$p['generation'],$phase,$ended,$why,$v['quota'],$v['expiry'],$v['used'],$v['mail']);
    if($phase!=='queued'||$now<$ended+86400*$p['grace'])return;
    $fresh=eqRead($o,$server,$v['mail']);
    if(!$fresh||$fresh['quota']!==$v['quota']||$fresh['expiry']!==$v['expiry']||$fresh['used']<$v['used']||eqClock($fresh,time())!==$why)return;
    $latest=eqPolicy();
    if(!$latest['enabled']||$latest['generation']!=$p['generation']||time()<$ended+86400*$latest['grace'])return;
    $current=v2safeOrder($id);
    if(!$current||$current['status']!=1||eqFingerprint($current,$server)!==$fp)return;
    $w=['mail'=>$fresh['mail'],'reason'=>$why,'ended'=>$ended];
    $w['notice']=eqReport($o,$fresh,$w,time());
    if(eqSql("UPDATE expiry_watch SET phase='checking',notice=?,next_try=? WHERE oid=? AND phase='queued'",$w['notice'],time()+120,$id)!==1)return;
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/del/'.rawurlencode($fresh['mail']),'POST');
    if(($r['success']??null)===false){
        eqSql("UPDATE expiry_watch SET phase='queued',next_try=? WHERE oid=?",time()+300,$id);return;
    }
    eqFinish($o,$server,$w);
}
function eqFlush(){
    $chat=v2raystore_getIncomeReportChatId();if(!$chat)return;
    $q=eqSql('SELECT * FROM expiry_outbox WHERE due<=? ORDER BY id LIMIT 5',time());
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
function expiryRun(){
    $key='expiry:'.substr(hash('sha256',__DIR__),0,40);
    if(!eqSql('SELECT GET_LOCK(?,0)',$key)->fetch_row()[0])return;
    try{
        eqInit();$p=eqPolicy();
        if($p['enabled']){
            $until=microtime(true)+16;
            eqSql('DELETE w FROM expiry_watch w LEFT JOIN orders_list o ON o.id=w.oid WHERE o.id IS NULL OR o.status<>1');
            $rows=eqSql("SELECT o.id FROM orders_list o JOIN server_config s ON s.id=o.server_id WHERE o.status=1 AND s.type='sanaei_new' AND o.id>? ORDER BY o.id LIMIT 60",$p['scan_id']);
            $last=0;
            while($row=$rows->fetch_assoc()){
                $last=(int)$row['id'];
                try{eqCheck($last);}catch(Throwable $e){error_log('Expiry check failed: '.$last.' code '.$e->getCode());}
                if(microtime(true)>=$until)break;
            }
            eqSql('UPDATE expiry_policy SET scan_id=? WHERE id=1 AND generation=?',$last,$p['generation']);
        }
        eqFlush();
    }finally{eqSql('SELECT RELEASE_LOCK(?)',$key);}
}
