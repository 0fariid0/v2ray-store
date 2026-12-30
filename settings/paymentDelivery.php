<?php
// 3.9.33 accepts only ASCII login labels of at most 48 characters.
function v2storePanelLabel(){
    global $botToken;
    static $labels=[];
    $id=explode(':',(string)$botToken,2)[0];
    if(!preg_match('/^[0-9]{1,20}$/D',$id)) return 'v2ray-store';
    if(isset($labels[$id])) return $labels[$id];
    $fallback='bot-'.$id;
    $key='PANEL_LOGIN_NAME_'.$id;
    try{
        $cache=json_decode(v2raystore_getSettingValue($key,''),true);
        $name=(string)($cache['name']??'');
        if(!preg_match('/^[A-Za-z0-9_]{1,48}$/D',$name)) $name='';
        if((int)($cache['until']??0)>time()) return $labels[$id]=$name?:$fallback;
        $me=bot('getMe',['_timeout'=>4]);
        $valid=!empty($me->ok) && (string)($me->result->id??'')===$id
            && preg_match('/^[A-Za-z0-9_]{1,48}$/D',(string)($me->result->username??''));
        if($valid) $name=$me->result->username;
        $labels[$id]=$name?:$fallback;
        v2raystore_setSettingValue($key,json_encode(['name'=>$name,'until'=>time()+($valid?21600:120)]));
    }catch(Throwable $e){ error_log('Panel login label lookup unavailable'); }
    return $labels[$id]??$fallback;
}

// Delivery retries consume only committed payments. They never call a fulfillment handler.
function v2storeDrainPayments(){
    global $connection;
    try{
        $rows=$connection->query("SELECT hash_id FROM pays WHERE delivery_due BETWEEN 1 AND UNIX_TIMESTAMP() AND state='approved' ORDER BY delivery_due,id LIMIT 8");
        while($row=$rows->fetch_assoc()) v2storeDeliverPayment($row['hash_id']);
    }catch(Throwable $e){ error_log('Payment delivery queue unavailable: '.$e->getCode()); }
    try{v2safeDrainRotations();}catch(Throwable $e){error_log('Rotation delivery unavailable');}
}

function v2storeDeliverPayment($hash,$result=null){
    global $connection,$dbName,$admin;
    $key='delivery:'.substr(hash('sha256',$dbName.':'.$hash),0,48);
    $locked=false;
    try{
        $locked=(int)$connection->query("SELECT GET_LOCK('$key',0)")->fetch_row()[0]===1;
        if(!$locked) return false;
        $pay=v2raystore_getPayByHash($hash);
        if(!$pay || $pay['state']!=='approved' || !(int)$pay['delivery_due']) return false;
        if($result===null && (int)$pay['delivery_due']>time()) return false;
        $id=(int)$pay['id'];
        $auto=!empty($pay['auto_approved']);
        $job=json_decode((string)$pay['delivery_data'],true)?:[];
        $result=$job['result']??$result??['ok'=>true,'type'=>$pay['type'],'user_id'=>$pay['user_id'],
            'order_ids'=>json_decode((string)$pay['auto_approved_orders'],true)?:[]];
        $job['result']=$result;
        $save=static function($due) use ($connection,$id,&$job){
            $data=json_encode($job,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
            $s=$connection->prepare("UPDATE pays SET delivery_due=?, delivery_data=? WHERE id=? AND state='approved' AND delivery_due>0");
            $s->bind_param('isi',$due,$data,$id);
            if(!$s->execute()) throw new RuntimeException('delivery checkpoint');
            $s->close();
        };
        $job['attempt']=1+(int)($job['attempt']??0);
        $due=time()+([1=>60,2=>120,3=>300,4=>600,5=>1800][$job['attempt']] ?? 3600);
        $save($due);
        if(empty($job['status'])){
            try{
                $job['status']=!$auto || v2raystore_updateAdminPayMessageStatus($hash,
                    v2raystore_approvalStatusTextFromResult($result,true),'success',(int)$pay['user_id'],
                    v2raystore_approvalCopyTextFromResult($result));
            }catch(Throwable $e){$job['status']=false;}
            $save($due);
        }
        if(empty($job['report'])){
            try{
                $res=v2storeSendPaymentReport($hash,$result,$auto);
                $job['report']=$res===true || !empty($res->ok);
                $job['error']=(string)($res->description??'پاسخ قطعی از تلگرام دریافت نشد.');
                $due=max($due,time()+(int)($res->parameters->retry_after??0));
            }catch(Throwable $e){$job['report']=false; $job['error']='ساخت یا ارسال گزارش کامل نشد.';}
            $save($due);
        }
        if(empty($job['customer'])){
            $job['customer']=false;$customerComplete=true;
            if(in_array($pay['type'],['BUY_SUB','RENEW_ACCOUNT'],true)){
                foreach(json_decode((string)$pay['auto_approved_orders'],true)?:[] as $oid){
                    if(!empty($job['customer_orders'][$oid]))continue;
                    try{
                        $guard=v2safeLock($oid);
                        $order=$guard?v2safeOrder($oid):null;
                        if(!$guard){$customerComplete=false;continue;}
                        if(!$order || (int)$order['userid']!==(int)$pay['user_id'] || (int)$order['status']!==1){$job['customer_orders'][$oid]=true;continue;}
                        $job['customer_orders'][$oid]=v2safeDeliverOrder($order,$pay);
                        if(!$job['customer_orders'][$oid])$customerComplete=false;
                    }catch(Throwable $e){$customerComplete=false;}
                    finally{unset($guard);}
                    $save($due);
                }
            }
            $job['customer']=$customerComplete;
            $save($due);
        }
        if($job['status'] && $job['report'] && $job['customer']) $save(0);
        elseif($job['attempt']===6){
            $failed=[];
            if(!$job['status']) $failed[]='ویرایش رسید مدیریت';
            if(!$job['report']) $failed[]='گزارش آمار: '.$job['error'];
            if(!$job['customer'])$failed[]='ارسال لینک مشتری';
            $save(max($due,time()+3600));
            bot('sendMessage',['chat_id'=>$admin,'text'=>"⚠️ پس از چند تلاش، تحویل پیام تأیید نشد.\nکد پرداخت: $hash\n".implode("\n",$failed)."\nسفارش ثبت شده است؛ دوباره تأیید نکنید."]);
        }
        elseif($job['attempt']>6)$save(max($due,time()+21600));
        return $job['report'];
    }catch(Throwable $e){
        error_log('Payment notification interrupted: '.$hash.' code='.$e->getCode());
        return false;
    }finally{
        if($locked) try{$connection->query("SELECT RELEASE_LOCK('$key')");}catch(Throwable $e){}
    }
}

// A timeout after submitting a change does not mean that the panel rejected it.
function v2storeWriteConfirmedOrRejected(&$response,$hash){
    if(is_array($response)) $response=(object)$response;
    if(is_object($response) && !empty(((array)($response->obj??[]))['nodePending'])){v2raystore_holdApprovalForReview($hash);return false;}
    if(is_object($response) && empty($response->uncertain)
        && in_array($response->success??null,[true,false,1,0,'1','0'],true)) return true;
    v2raystore_holdApprovalForReview($hash);
    return false;
}
