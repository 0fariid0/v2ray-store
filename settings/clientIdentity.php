<?php
// Never change panel names or credentials. Resolve first, then use the exact API name.
function v2id_name($name){
    $s=preg_replace('/[\s\p{Z}\p{Cf}\x{FE0F}]+/u','',(string)$name);
    return $s===null ? preg_replace('/\s+/','',(string)$name) : $s;
}
function v2id_values($client,$central=false){
    $client=(array)$client;$out=['uuid'=>[], 'password'=>[], 'subId'=>[]];
    foreach($out as $field=>$_){
        $v=(string)($client[$field]??($field==='uuid'&&!$central?($client['id']??''):''));
        if($v!=='' && $v!=='0')$out[$field]=[$v];
    }
    return $out;
}
function v2id_key($sid,$uuid,$name){return 'CLIENT_ID_'.hash('sha256',(int)$sid.'|'.($uuid!==''&&$uuid!=='0'?$uuid:v2id_name($name)));}
// Protocol secrets are case sensitive. Only actual RFC-shaped UUIDs can be folded.
function v2id_uuidKey($v){
    return preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$v)?strtolower($v):$v;
}
function v2id_linkHints($raw){
    $links=json_decode($raw,true);
    if(!is_array($links))$links=preg_split('/\R/',is_string($links)?$links:$raw);
    $out=[];
    foreach($links as $url){
        if(!is_string($url))continue;
        $url=trim($url);
        $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));
        $user=rawurldecode((string)parse_url($url,PHP_URL_USER));
        $secret='';$field='password';
        if($scheme==='vless'){$field='uuid';$secret=$user;}
        elseif($scheme==='vmess'){
            $field='uuid';
            $obj=json_decode((string)base64_decode(strtr(strtok(substr($url,8),'?#')?:'','-_','+/'),true),true);
            $secret=$obj['id']??$user;
        }elseif($scheme==='trojan')$secret=$user;
        elseif($scheme==='ss'){
            $pair=$user;
            $pass=parse_url($url,PHP_URL_PASS);
            if(is_string($pass))$pair.=':'.rawurldecode($pass);
            if($pair==='')$pair=strtok(substr($url,5),'?#')?:'';
            if(!str_contains($pair,':'))$pair=(string)base64_decode(strtr($pair,'-_','+/'),true);
            if($user==='' && str_contains($pair,'@'))$pair=substr($pair,0,strrpos($pair,'@'));
            $secret=explode(':',$pair,2)[1]??'';
            if(str_starts_with($pair,'2022-') && str_contains($secret,':'))$secret=substr($secret,strrpos($secret,':')+1);
        }elseif(in_array($scheme,['https','http'],true) && preg_match('~/(?:sub|json)/([^/]+)/?$~',(string)parse_url($url,PHP_URL_PATH),$m)){
            $field='subId';$secret=rawurldecode($m[1]);
        }
        if(is_string($secret)&&strlen($secret)>=8 && strlen($secret)<=512)$out[$field][]=$secret;
    }
    return $out;
}
function v2id_known($sid,$uuid,$name){
    $saved=json_decode(v2raystore_getSettingValue(v2id_key($sid,$uuid,$name),'{}'),true);
    $known=['uuid'=>[], 'password'=>[], 'subId'=>[]];
    foreach($known as $f=>$_)if(is_array($saved[$f]??null))$known[$f]=array_values(array_filter($saved[$f],'is_string'));
    // Legacy orders store either UUID or the protocol password in uuid.
    if($uuid!==''&&$uuid!=='0'){$known['uuid'][]=$uuid;$known['password'][]=$uuid;}
    // Existing subscription links can bootstrap recovery before aliases were saved.
    global $connection;
    if(isset($connection) && $uuid!=='' && $uuid!=='0'){
        $q=$connection->prepare('SELECT `token`, `link` FROM `orders_list` WHERE server_id=? AND uuid=? AND BINARY uuid=BINARY ? ORDER BY id DESC LIMIT 2');
        if($q){$q->bind_param('iss',$sid,$uuid,$uuid);$q->execute();$rs=$q->get_result();$row=$rs->num_rows===1?$rs->fetch_assoc():null;$q->close();
            $token=trim((string)($row['token']??''));
            if($token!=='' && $token!=='0' && !preg_match('/^[A-Za-z0-9]{30}$/D',$token) && strpos($token,'://')===false)$known['subId'][]=$token;
            $known['hints']=v2id_linkHints((string)($row['link']??''));
            if(str_contains($token,'://'))$known['hints']=array_merge_recursive($known['hints'],v2id_linkHints($token));
        }
    }
    return $known;
}
function v2id_select($records,$known,$name){
    $groups=[];$strong=[];$names=[];$hints=[];
    foreach($records as $record){
        $c=(array)$record['client'];$email=(string)($c['email']??'');if($email==='')continue;
        $values=v2id_values($c,!empty($record['central']));
        if(!isset($groups[$email]))$groups[$email]=['email'=>$email,'uuid'=>[],'password'=>[],'subId'=>[]];
        foreach($values as $f=>$vv){
            $groups[$email][$f]=array_values(array_unique(array_merge($groups[$email][$f],$vv)));
            $keys=$known[$f]??[];
            if($f==='uuid'){
                $keys=array_map('v2id_uuidKey',$keys);
                $vv=array_map('v2id_uuidKey',$vv);
            }
            if(array_intersect($keys,$vv))$strong[$email]=true;
            $links=$known['hints'][$f]??[];
            if($f==='uuid')$links=array_map('v2id_uuidKey',$links);
            if(array_intersect($links,$vv))$hints[$email][$f]=true;
        }
        if($name!=='' && v2id_name($email)===v2id_name($name))$names[$email]=true;
    }
    if(count($strong)>1)return null;
    if($strong)return $groups[array_key_first($strong)];
    if(count($hints)===1){
        $mail=array_key_first($hints);
        // A single saved URI is not enough to redirect a renamed service.
        if((count($names)===1 && isset($names[$mail])) || (!$names && count($hints[$mail])>=2))return $groups[$mail];
    }
    return null;
}
function v2id_resolve($sid,$uuid='',$name='',$rows=null,$server=null,&$failure=null){
    $failure='پاسخ کامل برای شناسایی مشتری از پنل دریافت نشد؛ اتصال و دسترسی API را بررسی کنید.';
    $sid=(int)$sid;$uuid=trim((string)$uuid);$name=trim((string)$name);
    if($sid<=0)return null;
    if($name==='')$name=v2raystore_orderRemarkByUuid($sid,$uuid);
    $known=v2id_known($sid,$uuid,$name);
    if(!is_array($server))$server=v2raystore_orderServerConfig($sid);
    $records=[];
    // First try the canonical saved name; only a credential match bypasses the full search.
    if(($server['type']??'')==='sanaei_new' && $name!==''){
        $saved=json_decode(v2raystore_getSettingValue(v2id_key($sid,$uuid,$name),'{}'),true);
        $candidate=(string)($saved['email']??$name);
        // The HTTP helper already refreshes a failed GET once.
        foreach(array_unique([$candidate,$name,v2id_name($name)]) as $candidate){
            if($candidate==='')continue;
            $refresh=false;
            try{$direct=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/get/'.rawurlencode($candidate),'GET',null,$refresh);}catch(Throwable $e){$direct=null;}
            if(($direct['success']??false)===true && is_array($direct['obj']['client']??null)){
                $found=v2id_select([['client'=>$direct['obj']['client'],'central'=>true]],$known,'');
                if($found && $found['email']===$candidate)return v2id_save($sid,$uuid,$name,$found);
            }
        }
    }
    // The central list retains all three credentials even with detached/disabled inbounds.
    if(($server['type']??'')==='sanaei_new'){
        try{$r=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list','GET');}catch(Throwable $e){$r=null;}
        if(is_array($r)&&($r['success']??false)===true&&is_array($r['obj']??null)){
            $valid=array_is_list($r['obj']);
            foreach($r['obj'] as $c){if(!is_array($c)&&!is_object($c)){$valid=false;break;}$c=(array)$c;$c=(array)($c['client']??$c);if(!is_string($c['email']??null)||$c['email']===''){$valid=false;break;}$records[]=['client'=>$c,'central'=>true];}
            $found=v2id_select($records,$known,$name);
            // A complete central response is authoritative, including ambiguity/not found.
            if($valid){
                if($found)return v2id_save($sid,$uuid,$name,$found);
                $failure='در فهرست پنل تطابق یکتای معتبر پیدا نشد؛ نام و شناسه‌های سفارش را با همان سرور مقایسه کنید.';
                return null;
            }
            $records=[];
        }
    }
    if(($server['type']??'')==='sanaei_new' && isset($GLOBALS['v2_view']))return null;
    if($rows===null){$j=getJson($sid);$rows=($j&&!empty($j->success)&&is_array($j->obj??null))?$j->obj:null;}
    if(!is_array($rows))return null;
    foreach($rows as $row){
        $row=(array)$row;
        if(function_exists('v2raystore_isSupportedInboundProtocol') && isset($row['protocol']) && !v2raystore_isSupportedInboundProtocol(strtolower($row['protocol'])))continue;
        $settings=$row['settings']??null;
        if(is_string($settings))$settings=json_decode($settings,true);else $settings=(array)$settings;
        if(!is_array($settings)||!array_key_exists('clients',$settings)||($settings['clients']!==null&&!is_array($settings['clients'])))return null;
        foreach($settings['clients']??[] as $c)$records[]=['client'=>(array)$c,'central'=>false];
    }
    $found=v2id_select($records,$known,$name);
    return $found?v2id_save($sid,$uuid,$name,$found):null;
}
function v2id_save($sid,$uuid,$name,$found){
    // Preserve absent fields when a protocol is disabled, replace fields actually read.
    $key=v2id_key($sid,$uuid,$name);$old=json_decode(v2raystore_getSettingValue($key,'{}'),true);
    foreach(['uuid','password','subId'] as $f)if(!$found[$f]&&is_array($old[$f]??null))$found[$f]=$old[$f];
    $json=json_encode($found,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json!==v2raystore_getSettingValue($key,'')){
        try{
            if(!v2raystore_setSettingValue($key,$json))error_log('Client identity cache write failed');
        }catch(Throwable $e){error_log('Client identity cache write failed');}
        // A failed cache write does not invalidate the live, verified identity.
    }
    return $found;
}

// Read-only recovery for panels whose detail endpoint temporarily fails.
function v2id_readClient($server,$email,$listOnly=false){
    $response=$listOnly?null:v2raystore_sanaeiRequestJson($server,'/panel/api/clients/get/'.rawurlencode($email),'GET');
    $obj=is_array($response)?($response['obj']??null):null;
    if(!empty($response['success']) && is_array($obj) && is_array($obj['client']??null) && ($obj['client']['email']??'')===$email)return $response;
    $list=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list','GET');
    if(empty($list['success']) || !is_array($list['obj']??null))return null;
    $matches=[];
    foreach($list['obj'] as $row){
        if(!is_array($row))continue;
        $client=$row['client']??$row;
        if(!is_array($client)||($client['email']??'')!==$email)continue;
        $data=['client'=>$client];
        $traffic=$row['traffic']??null;
        if(is_array($traffic) && ($traffic['email']??$email)===$email && isset($traffic['up'],$traffic['down']) && is_numeric($traffic['up']) && is_numeric($traffic['down']) && $traffic['up']>=0 && $traffic['down']>=0)
            $data['usedTraffic']=(int)$traffic['up']+(int)$traffic['down'];
        if(array_key_exists('inboundIds',$row))$data['inboundIds']=$row['inboundIds'];
        $matches[]=$data;
    }
    return count($matches)===1?['success'=>true,'obj'=>$matches[0]]:null;
}

// Only an authoritative, complete list AND explicit negative trash lookups may retire an order.
// Keep the row for accounting, never delete payments or issue a panel mutation.
function v2id_hideAbsent($o,$server,$list=null){
    if(($server['type']??'')!=='sanaei_new'||(int)$o['server_id']!==(int)$server['id']||empty($o['uuid'])||empty($o['remark']))return false;
    $list??=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/list');
    if(($list['success']??null)!==true || !is_array($list['obj']??null)||!array_is_list($list['obj']))return false;
    $sid=$o['server_id'];$uuid=$o['uuid'];$name=$o['remark'];
    $known=v2id_known($sid,$uuid,$name);
    $saved=json_decode(v2raystore_getSettingValue(v2id_key($sid,$uuid,$name),'{}'),true);
    $names=array_unique(array_filter([$name,$saved['email']??'',v2id_name($name)]));
    $norm=array_map('v2id_name',$names);
    $seen=[];
    foreach($list['obj'] as $row){
        $c=$row['client']??$row;
        if(!is_array($c)||empty($c['email'])||!isset($c['uuid'],$c['password'],$c['subId'])||isset($seen[$c['email']]))return false;
        $seen[$c['email']]=true;
        if(in_array(v2id_name($c['email']),$norm,true))return false;
        foreach(v2id_values($c,true) as $field=>$values){
            $keys=array_merge($known[$field]??[],$known['hints'][$field]??[]);
            if($field==='uuid'){$values=array_map('v2id_uuidKey',$values);$keys=array_map('v2id_uuidKey',$keys);}
            if(array_intersect($values,$keys))return false;
        }
    }
    $guard=v2safeLock($o['id']);if(!$guard)return false;
    $fresh=v2safeOrder($o['id']);
    if(!$fresh||$fresh['status']!=1||eqFingerprint($fresh,$server)!==eqFingerprint($o,$server)||$fresh['remark']!==$name)return false;
    if(v2raystore_schemaPatchDone('EXPIRY_DUAL_V1')){
        $pending=eqSql("SELECT oid FROM trash_watch WHERE oid=? AND phase IN ('checking','archived') UNION SELECT oid FROM expiry_watch WHERE oid=? AND phase='checking'",$o['id'],$o['id']);
        if($pending->num_rows)return false;
    }
    if(v2trashRead($server,$fresh)!==false)return false;
    foreach($names as $mail)if($mail!==($saved['email']??$name) && v2trashRead($server,$fresh,$mail)!==false)return false;
    return eqSql("UPDATE orders_list SET status=0 WHERE id=? AND status=1 AND server_id=? AND BINARY uuid=? AND BINARY remark=?",$o['id'],$sid,$uuid,$name)===1;
}
function v2id_requireRenew($id,$actor){
    $o=v2safeOrder($id);
    $why='';
    if(!$o||$o['status']!=1||(int)$o['userid']!==(int)$actor)$why='این سرویس در دسترس حساب شما نیست.';
    elseif(v2trialOrder($o)){sendMessage('اکانت تست قابل تمدید نیست.',v2raystore_inlineKeyboardJson([v2trialBuy()]));exit;}
    elseif(v2opsLocked($o))$why='این سرویس توسط مدیر قفل شده است.';
    else{
        $server=v2raystore_orderServerConfig($o['server_id']);
        if(!$server)$why='سرور پیدا نشد.';
        elseif($server['type']==='sanaei_new'){
            $state=v2viewScope(fn()=>v2viewSync($o),8);
            if(empty($state['found']))$why=!empty($state['hidden'])?'این سرویس از پنل حذف شده است.':'پنل سرویس را تأیید نکرد. بعداً دوباره بررسی کنید.';
        }
    }
    if($why!==''){if(!empty($GLOBALS['data']))alert($why,true);else sendMessage($why);exit;}
}
