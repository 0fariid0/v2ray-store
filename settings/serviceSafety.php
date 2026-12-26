<?php
// A service operation and its financial settlement share the same lock.
function v2safeLock($id){
    global $connection;
    if((int)$id<=0)return null;
    $key='rotate_order_'.(int)$id;
    $s=$connection->prepare('SELECT GET_LOCK(?,5) AS got');
    $s->bind_param('s',$key);$s->execute();$got=$s->get_result()->fetch_assoc()['got'];$s->close();
    if(!$got)return null;
    return new class($connection,$key){
        private $db,$key;
        function __construct($db,$key){$this->db=$db;$this->key=$key;}
        function __destruct(){try{$s=$this->db->prepare('SELECT RELEASE_LOCK(?)');$s->bind_param('s',$this->key);$s->execute();$s->close();}catch(Throwable $e){}}
    };
}
function v2safeOrder($id){
    global $connection;
    $s=$connection->prepare('SELECT * FROM orders_list WHERE id=? LIMIT 1');
    $s->bind_param('i',$id);$s->execute();$r=$s->get_result()->fetch_assoc();$s->close();return $r;
}
function v2safeRejected($msg){return (object)['success'=>false,'msg'=>$msg];}
function v2safeClientPayload($client){
    $client['id']=$client['uuid']??$client['id']??'';
    unset($client['uuid']);
    if(is_string($client['allowedIPs']??null))$client['allowedIPs']=preg_split('/[\s,]+/',trim($client['allowedIPs']),-1,PREG_SPLIT_NO_EMPTY);
    if(is_string($client['reverse']??null))$client['reverse']=json_decode($client['reverse'],true);
    if(empty($client['forwardedPorts']))unset($client['forwardedPorts']);
    return v2raystore_sanaeiNewNormalizeClientPayload($client);
}
function v2safeCentralTraffic($server,$sid,$uuid,$volume,$days,$editType){
    $name=v2raystore_orderRemarkByUuid($sid,$uuid);
    $identity=v2id_resolve($sid,(string)$uuid,$name,null,$server);
    if(!$identity)return v2safeRejected('شناسه سرویس روی پنل تأیید نشد.');
    $email=$identity['email'];
    $client=v2id_readClient($server,$email)['obj']['client']??null;
    if(!$client || !v2id_select([['client'=>$client,'central'=>true]],$identity,''))return v2safeRejected('اطلاعات کامل سرویس دریافت نشد.');
    foreach(['totalGB','expiryTime','enable'] as $k)if(!array_key_exists($k,$client))return v2safeRejected('اطلاعات سرویس ناقص است.');
    $exact=is_array($editType)?$editType:[];
    if(isset($exact['expected'])){
        $v=$exact['expected'];
        if($email!==$v['email'] || $client['totalGB']!==$v['total'] || $client['expiryTime']!==$v['rawExpiry'] || $client['enable']!==$v['rawEnabled'])return v2safeRejected('سرویس تغییر کرده است.');
    }
    $reset=$editType==='renew';
    $payload=v2safeClientPayload($client);
    if(array_key_exists('total_bytes',$exact))$payload['totalGB']=(int)$exact['total_bytes'];
    elseif($volume!=0){$added=(int)floor($volume*1073741824);$payload['totalGB']=$reset?$added:max(0,(int)$client['totalGB'])+$added;}
    if(array_key_exists('expire_ms',$exact))$payload['expiryTime']=(int)$exact['expire_ms'];
    elseif($days!=0){$now=(int)floor(microtime(true)*1000);$payload['expiryTime']=($reset?$now:max($now,(int)$client['expiryTime']))+(int)($days*86400000);}
    if($reset||!empty($exact['force_enable']))$payload['enable']=true;
    $response=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/update/'.rawurlencode($email),'POST',$payload);
    if(empty($response['success']))return $response===null?null:(object)$response;
    if(!empty($response['obj']['nodePending']))return (object)$response;
    if($reset){
        $r=resetClientTraffic($sid,$email,0);
        if(empty($r->success)||!empty(((array)($r->obj??[]))['nodePending']))return (object)['success'=>false,'uncertain'=>true,'msg'=>'حجم و زمان ثبت شد ولی ریست مصرف تأیید نشد.'];
    }
    $after=v2id_readClient($server,$email)['obj']['client']??[];
    foreach(['totalGB','expiryTime','enable','limitHwid'] as $k){
        if(array_key_exists($k,$payload)&&(!array_key_exists($k,$after)||$after[$k]!=$payload[$k]))return (object)['success'=>false,'uncertain'=>true,'msg'=>'مقادیر نهایی پنل تأیید نشد.'];
    }
    return (object)$response;
}
function v2safeCancelSettle($pay,$reason){
    global $connection;
    $id=(int)$pay['id'];$uid=(int)$pay['user_id'];
    $refund=($pay['payment_method']??'')==='wallet'?(int)$pay['price']:max(0,(int)($pay['wallet_used']??0));
    $s=$connection->prepare("UPDATE pays p JOIN users u ON u.userid=p.user_id SET p.state='auto_cancelled',p.cancel_reason=?,p.cancelled_date=UNIX_TIMESTAMP(),p.delivery_due=0,u.wallet=u.wallet+? WHERE p.id=? AND p.user_id=? AND p.state='cancel_processing'");
    $s->bind_param('siii',$reason,$refund,$id,$uid);$s->execute();$ok=$s->affected_rows>0;$s->close();return $ok;
}
function v2safeClaimCancel($pay){
    global $connection;$id=(int)$pay['id'];
    $s=$connection->prepare("UPDATE pays SET state='cancel_processing',approval_error_date=UNIX_TIMESTAMP() WHERE id=? AND state='approved'");
    $s->bind_param('i',$id);$s->execute();$ok=$s->affected_rows===1;$s->close();return $ok;
}
function v2safeSnapshot($order){
    $server=v2raystore_orderServerConfig((int)$order['server_id']);
    if(($server['type']??'')!=='sanaei_new')return null;
    $identity=v2id_resolve((int)$order['server_id'],$order['uuid'],$order['remark'],null,$server);
    if(!$identity)return null;
    $obj=v2id_readClient($server,$identity['email'])['obj']??[];
    $c=$obj['client']??[];
    if(!isset($c['totalGB'],$c['expiryTime'],$c['uuid'],$c['subId'],$c['enable']) || !is_array($obj['inboundIds']??null))return null;
    $ids=array_map('intval',$obj['inboundIds']);sort($ids);
    return ['server'=>(int)$order['server_id'],'uuid'=>$c['uuid'],'sub'=>$c['subId'],'password'=>$c['password']??'','total'=>(int)$c['totalGB'],'expiry'=>(int)$c['expiryTime'],'enabled'=>(bool)$c['enable'],'inbounds'=>$ids];
}
function v2safeDeliverOrder($order,$pay){
    $opts=v2raystore_getAgentDeliveryLinkOptionsForOrder($order);
    $links=v2raystore_normalizeConfigLinksArray($order['link']);
    $sub=!empty($opts['sub'])?v2raystore_orderCurrentSubLink($order):'';
    if(!empty($opts['sub']) && !$sub)return false;
    if(!empty($opts['config']) && !$links)return false;
    $live=v2raystore_getOrderRemainingSummary($order);
    $volume=$live['remaining_gb_text']??'';
    $days=$live['remaining_days']??'';
    if($pay['type']==='RENEW_ACCOUNT')return v2raystore_sendRenewedServiceLinksToUser((int)$order['userid'],$order,$volume,$days);
    $server=v2raystore_orderServerConfig((int)$order['server_id']);
    return v2raystore_sendConfigLinksToUser((int)$order['userid'],$order['remark'],$order['protocol'],$volume,$days,$links,$sub,$server['type']??'',$opts);
}
function v2safeDrainRotations(){
    global $connection;
    require_once __DIR__.'/rotateLinks.php';
    $rows=$connection->query("SELECT type,value FROM setting WHERE type LIKE 'ROTATE\\_LINK\\_%' AND value<>'' ORDER BY id LIMIT 100");
    while($row=$rows->fetch_assoc()){
        if(!preg_match('/^ROTATE_LINK_(\d+)$/D',$row['type'],$m))continue;
        $id=(int)$m[1];$pending=json_decode($row['value'],true);
        if(empty($pending['applied'])||empty($pending['uuid'])||($pending['due']??0)>time()||($pending['tries']??0)>=6)continue;
        $guard=v2safeLock($id);if(!$guard)continue;
        try{
            $pending=json_decode(v2raystore_getSettingValue($row['type'],''),true);
            $order=v2safeOrder($id);
            if(!$order||empty($pending['applied'])||($order['uuid']??null)!==($pending['uuid']??null)||($order['token']??null)!==($pending['subId']??null)||($pending['due']??0)>time()||($pending['tries']??0)>=6)continue;
            $opts=v2raystore_getAgentDeliveryLinkOptionsForOrder($order);
            $sub=$opts['sub']?v2raystore_orderCurrentSubLink($order):'';
            if($opts['sub']&&!$sub)continue;
            $links=$opts['config']?v2raystore_normalizeConfigLinksArray($order['link']):[];
            $pending['tries']=1+($pending['tries']??0);$pending['due']=time()+min(1800,60*2**$pending['tries']);
            v2raystore_setSettingValue($row['type'],json_encode($pending));
            if(v2rotateNotify((int)$order['userid'],$order['remark'],$links,$sub))v2raystore_setSettingValue($row['type'],'');
        }finally{unset($guard);}
    }
}
