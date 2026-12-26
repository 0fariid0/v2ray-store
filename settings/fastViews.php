<?php
// Only list hints live in this table. Never use these values to approve a
// payment, modify a service or decide that a remote record was deleted.
function v2viewInit(){
    if(v2raystore_schemaPatchDone('VIEW_HINTS_V1'))return;
    eqSql("CREATE TABLE IF NOT EXISTS v2_view_hints (
        oid BIGINT PRIMARY KEY, sid BIGINT NOT NULL, identity_key CHAR(64) NOT NULL,
        checked BIGINT NOT NULL, expires BIGINT NOT NULL, remaining BIGINT NULL,
        seen BIGINT NOT NULL, online TINYINT NOT NULL, INDEX(checked)
    ) ENGINE=InnoDB");
    v2raystore_markSchemaPatchDone('VIEW_HINTS_V1');
}

function v2viewWrite($server,$index){
    if(!is_array($index)||!$index)return;
    v2viewInit();
    $sid=(int)$server['id'];
    $stamp=time();
    $q=eqSql("SELECT id,uuid FROM orders_list WHERE server_id=? AND status=1",$sid);
    $batch=[];
    while($row=$q->fetch_assoc()){
        $id=(string)$row['uuid'];
        $v=$index[$id]??null;
        if(!isset($v['used'],$v['quota'],$v['expiry']))continue;
        $left=$v['quota']>0?max(0,$v['quota']-$v['used']):null;
        $batch[]=[$row['id'],$sid,hash('sha256',$id),$stamp,$v['expiry'],$left,$v['seen']??0,0,$v['mail']];
    }
    if(!$batch)return;
    // One optional request per panel, independent of the number of customers.
    $online=[];
    try{
            $r=v2viewScope(fn()=>v2raystore_sanaeiRequestJson($server,'/panel/api/clients/onlines','POST'),1.8);
            if(($r['success']??false)===true && is_array($r['obj']??null)){
                foreach($r['obj'] as $name)if(is_string($name))$online[$name]=true;
            }
    }catch(Throwable $e){}
    foreach(array_chunk($batch,150) as $chunk){
        $args=[];
        foreach($chunk as $item){
            $name=array_pop($item);
            $item[7]=(int)isset($online[$name]);
            array_push($args,...$item);
        }
        eqSql('INSERT INTO v2_view_hints(oid,sid,identity_key,checked,expires,remaining,seen,online) VALUES '.
            implode(',',array_fill(0,count($chunk),'(?,?,?,?,?,?,?,?)')).
            ' ON DUPLICATE KEY UPDATE sid=VALUES(sid),identity_key=VALUES(identity_key),checked=VALUES(checked),
             expires=VALUES(expires),remaining=VALUES(remaining),seen=VALUES(seen),online=VALUES(online)',...$args);
    }
    eqSql('DELETE FROM v2_view_hints WHERE checked<? LIMIT 500',$stamp-86400);
}

function v2viewList($rows){
    foreach($rows as &$row){
        if(($row['last_online_state']??'')==='online' && ($row['last_online_checked_at']??0)<time()-100){
            $row['last_online_state']='unknown';
            $row['last_online_text']='';
        }
    }
    unset($row);
    if(!$rows || !v2raystore_schemaPatchDone('VIEW_HINTS_V1'))return $rows;
    $ids=array_map('intval',array_column($rows,'id'));
    if(!$ids)return $rows;
    try{
        $q=eqSql("SELECT * FROM v2_view_hints WHERE checked>=? AND oid IN (".implode(',',$ids).")",time()-300);
        $map=[];
        while($v=$q->fetch_assoc())$map[$v['oid']]=$v;
        foreach($rows as &$o){
            $v=$map[$o['id']]??null;
            if(!$v || $v['sid']!=$o['server_id'] || $v['identity_key']!==hash('sha256',(string)$o['uuid']))continue;
            // Do not override a newer renewal with a previous scan.
            if((int)$o['expire_date']===(int)$v['expires']){
                $o['view_left']=$v['remaining'];
            }
            $o['last_online_at']=$v['seen'];
            $o['last_online_checked_at']=$v['checked'];
            $o['last_online_state']=$v['online'] && $v['checked']>=time()-100?'online':'offline';
            $o['last_online_text']='';
        }
        unset($o);
    }catch(Throwable $e){/* A cache outage cannot prevent navigation. */}
    return $rows;
}

// This scope is confined to rendering a single detail view. Even within a
// webhook the next view or action starts with a fresh panel read.
function v2viewScope($render,$seconds=5.0){
    $previous=$GLOBALS['v2_view']??null;
    $GLOBALS['v2_view']=['until'=>microtime(true)+$seconds,'responses'=>[]];
    try{return $render();}
    finally{$GLOBALS['v2_view']=$previous;}
}
function v2viewHttp($curl){
    if(isset($GLOBALS['v2_view'])){
        $ms=(int)(1000*($GLOBALS['v2_view']['until']-microtime(true)));
        if($ms<1)return false;
        curl_setopt($curl,CURLOPT_CONNECTTIMEOUT_MS,min(1600,$ms));
        curl_setopt($curl,CURLOPT_TIMEOUT_MS,$ms);
    }
    return curl_exec($curl);
}

function v2viewSync($order,$updateDb=true){
    $server=v2raystore_orderServerConfig($order['server_id']);
    if(($server['type']??'')!=='sanaei_new')return v2raystore_syncOrderExpiryFromPanel($order,true);
    if(v2raystore_schemaPatchDone('EXPIRY_DUAL_V1')){
        try{
            $w=eqSql("SELECT fingerprint,mail FROM trash_watch WHERE oid=? AND phase='archived'",$order['id'])->fetch_assoc();
            if($w && $w['fingerprint']===eqFingerprint($order,$server) && ($trash=v2trashRead($server,$order,$w['mail'])))return v2trashSummary($trash);
        }catch(Throwable $e){}
    }
    $snapshot=v2raystore_sanaeiNewDetailSnapshot($server,$order);
    if(!$snapshot){
        $trash=v2trashRead($server,$order);
        if($trash)return v2trashSummary($trash);
        if($updateDb && $trash===false && v2id_hideAbsent($order,$server))return ['hidden'=>true,'found'=>false,'checked'=>false];
        // Missing/partial data during a view is never proof of deletion.
        return ['found'=>false,'checked'=>false];
    }
    $expire=$snapshot['expire_date'];
    if($updateDb && $expire>0 && $expire!=(int)$order['expire_date']){
        eqSql('UPDATE orders_list SET expire_date=?,notif=0 WHERE id=? AND server_id=? AND BINARY uuid=? AND expire_date=?',
            $expire,$order['id'],$order['server_id'],$order['uuid'],$order['expire_date']);
    }
    return ['found'=>true,'checked'=>true,'expire_date'=>$expire,'snapshot'=>$snapshot];
}

// Build one lookup per server for subscription searches. Only a unique
// credential match can take the shortcut. Aliases use the normal resolver.
function v2viewSubIndex($sid){
    $server=v2raystore_orderServerConfig($sid);
    if(($server['type']??'')!=='sanaei_new')return [];
    $r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list');
    if(($r['success']??null)!==true || !is_array($r['obj']??null))return [];
    $map=[];
    foreach($r['obj'] as $row){
        $c=$row['client']??$row;
        if(!is_array($c)||empty($c['email']))continue;
        foreach(array_unique([$c['uuid']??'',$c['password']??'']) as $id){
            if(!is_string($id)||$id===''||$id==='0')continue;
            $map[$id]=array_key_exists($id,$map)?false:trim((string)($c['subId']??''));
        }
    }
    return $map;
}

function v2viewFindSub($result,$needle,$bulk=false){
    return v2viewScope(function()use($result,$needle,$bulk){
        $indexes=[];$ids=[];
        while($o=$result->fetch_assoc()){
            if(microtime(true)>=$GLOBALS['v2_view']['until'])return null;
            $sid=(int)$o['server_id'];
            $token=trim((string)$o['token']);
            if($bulk && preg_match('~^https?://~i',$token)){
                $link=$token;
            }else{
                $indexes[$sid]??=v2viewSubIndex($sid);
                $sub=$indexes[$sid][$o['uuid']]??null;
                if($sub===false)continue;
                if(!$bulk){
                    if(!$sub)$sub=v2raystore_findPanelSubId($sid,$token,$o['uuid'],$o['inbound_id'],$o['remark']);
                    if($sub!=='' && $sub===$needle)return [(int)$o['id']];
                    continue;
                }
                $link=$sub?v2raystore_panelSubLinkBySubId($sid,$sub):'';
                if($link==='')$link=v2raystore_orderCurrentSubLink($o);
            }
            if($link!=='' && farid_subLinkMatchesInput($link,$needle))$ids[]=(int)$o['id'];
        }
        return microtime(true)>=$GLOBALS['v2_view']['until']?null:$ids;
    },$bulk?12:5);
}
