<?php
// The centralized 3x-ui API reads ClientRecord.uuid but writes Client.id.
function v2rotateCentral($order, $server) {
    $sid = (int)$order['server_id'];
    $oid = (int)$order['id'];
    $old = (string)$order['uuid'];
    $key = 'ROTATE_LINK_' . $oid;
    $pending = json_decode(v2raystore_getSettingValue($key, ''), true);
    if (!is_array($pending) || !in_array($old,[$pending['old']??null,$pending['uuid']??null],true) || ($pending['sid'] ?? null) !== $sid) {
        $identity = v2id_resolve($sid, $old, $order['remark'], null, $server);
        if (!$identity) throw new RuntimeException('هویت کلاینت روی پنل مشخص نشد.');
        $email = $identity['email'];
        $detail = v2id_readClient($server, $email)['obj'] ?? [];
        $client = $detail['client'] ?? [];
        if (!v2id_select([['client'=>$client,'central'=>true]], $identity, ''))
            throw new RuntimeException('شناسهٔ کلاینت روی پنل تأیید نشد.');
        $rows = v2raystore_renewInboundRows($sid);
        $ids = v2raystore_renewInboundIdsStrict($detail['inboundIds'] ?? null);
        if (!$ids) {
            $state=v2raystore_renewClientInboundState($sid,$server,$email,$old,$rows);
            $ids=!empty($state['ok']) ? $state['ids'] : [];
        }
        if (!empty($detail['externalLinks'])) throw new RuntimeException('این سرویس لینک خارجی دارد که این پنل نمی‌تواند دسترسی آن را قطع کند. ابتدا لینک خارجی را در سرور مبدأ عوض کنید.');
        if (!$rows || !$ids) throw new RuntimeException('اینباندهای فعال سرویس از پنل دریافت نشد.');
        $sizes = []; $expected = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if (!$row || !v2raystore_isSupportedInboundProtocol($row->protocol ?? ''))
                throw new RuntimeException('پروتکل این سرویس برای تعویض یکپارچه پشتیبانی نمی‌شود.');
            if ($row->enable ?? true) $expected[]=$row->protocol==='shadowsocks'?'ss':$row->protocol;
            if ($row->protocol === 'shadowsocks') {
                $n = v2raystore_shadowsocksRequiredKeyBytes($row);
                if ($n) $sizes[$n] = true;
            }
        }
        if (count($sizes)>1) throw new RuntimeException('اندازهٔ کلید اینباندهای شادو با هم سازگار نیست.');
        $pending = ['sid'=>$sid,'old'=>$old,'email'=>$email,'prev'=>v2id_values($client,true),
            'expected'=>array_values(array_unique($expected)), 'uuid'=>generateUID(),'password'=>$sizes ? base64_encode(random_bytes(array_key_first($sizes))) : bin2hex(random_bytes(24)),
            'subId'=>bin2hex(random_bytes(8))];
        $oldLinks=v2raystore_sanaeiRequestJson($server,'/panel/api/clients/links/'.rawurlencode($email),'GET');
        if(empty($oldLinks['success']) || !is_array($oldLinks['obj']??null) || !$oldLinks['obj'])
            throw new RuntimeException('لینک‌های قبلی برای بررسی کامل دریافت نشد.');
        $pending['expectedLinks']=[];
        foreach($oldLinks['obj'] as $url){
            $scheme=strtolower(strtok($url,':'));
            $k=in_array($scheme,['vless','vmess'],true)?'uuid':'password';
            $next=v2rotateUri($url,(string)($client[$k]??''),$pending[$k]);
            if($next===null)throw new RuntimeException('یکی از لینک‌های قبلی قابل اعتبارسنجی نیست.');
            $pending['expectedLinks'][]=hash('sha256',$next);
        }
        if (!v2raystore_setSettingValue($key,json_encode($pending)))
            throw new RuntimeException('اطلاعات لازم برای ادامهٔ امن تعویض ذخیره نشد.');
    }
    $email = $pending['email'];
    $read = function() use ($server,$email) { return v2id_readClient($server,$email)['obj']['client'] ?? []; };
    $matches = function($c) use ($pending) {
        foreach (['uuid','password','subId'] as $k) if (($c[$k] ?? null) !== $pending[$k]) return false;
        return true;
    };
    $client = $read();
    if (!$matches($client) || empty($pending['applied'])) {
        foreach (['uuid','password','subId'] as $k) {
            $v = (string)($client[$k] ?? '');
            if (!$client || ($v !== $pending[$k] && $v !== ($pending['prev'][$k][0] ?? '')))
                throw new RuntimeException('شناسهٔ کلاینت عوض شده است؛ وضعیت پنل را بررسی کنید.');
        }
        foreach (['enable','totalGB','expiryTime'] as $k) if (!array_key_exists($k,$client))
            throw new RuntimeException('تنظیمات فعلی کلاینت کامل دریافت نشد.');
        $payload = $client;
        unset($payload['uuid']);
        if (is_string($payload['allowedIPs'] ?? null)) {
            $payload['allowedIPs']=preg_split('/[\s,]+/',trim($payload['allowedIPs']),-1,PREG_SPLIT_NO_EMPTY);
        }
        if (empty($payload['forwardedPorts'])) unset($payload['forwardedPorts']);
        $payload['id'] = $pending['uuid'];
        $payload['password'] = $pending['password'];
        $payload['subId'] = $pending['subId'];
        // Record represents reverse as serialized JSON, while the write API expects an object.
        if (is_string($payload['reverse'] ?? null)) $payload['reverse'] = json_decode($payload['reverse'],true);
        $response = v2raystore_sanaeiRequestJson($server,'/panel/api/clients/update/'.rawurlencode($email),'POST',v2raystore_sanaeiNewNormalizeClientPayload($payload));
        if (empty($response['success']) || !empty($response['obj']['nodePending']) || !$matches($read()))
            throw new RuntimeException('پنل تعویض کامل را تأیید نکرد. با همین دکمه ادامه دهید.');
        $pending['applied'] = true;
        v2raystore_setSettingValue($key,json_encode($pending));
    }
    $links = v2raystore_sanaeiNewClientLinksFromPanel($sid,$email,$pending['uuid']);
    $seen=[];$actual=[];
    foreach ($links as $url) {
        $scheme=strtolower(strtok($url,':'));
        $secret=in_array($scheme,['vless','vmess'],true) ? $pending['uuid'] : $pending['password'];
        if (v2rotateUri($url,$secret,$secret)===null) throw new RuntimeException('لینک برگشتی پنل با شناسهٔ جدید مطابقت ندارد؛ دوباره تلاش کنید.');
        $seen[]=$scheme;
        $actual[]=hash('sha256',v2rotateUri($url,$secret,$secret));
    }
    if (!$links || (!empty($pending['expectedLinks']) ? array_diff($pending['expectedLinks'],$actual) : array_diff($pending['expected'],$seen))) throw new RuntimeException('لینک‌های جدید هنوز از پنل دریافت نشد؛ با همین دکمه ادامه دهید.');
    return [$pending['uuid'],$pending['subId'],$links];
}

function v2rotateNotify($owner, $remark, $links, $sub) {
    $heading = "🔐 لینک شما تغییر کرد.\n🔮 سرویس: <b>".htmlspecialchars($remark,ENT_QUOTES,'UTF-8')."</b>";
    $messages = [];
    if ($sub !== '') $messages[] = "لینک اشتراک جدید:\n<code>".htmlspecialchars($sub,ENT_QUOTES,'UTF-8')."</code>";
    foreach ($links as $url) $messages[] = "لینک اتصال جدید:\n<code>".htmlspecialchars($url,ENT_QUOTES,'UTF-8')."</code>";
    foreach ($messages as $i=>$body) {
        $r = sendMessage(($i===0 ? $heading."\n\n" : '').$body,null,'HTML',$owner);
        if (empty($r->ok)) return false;
    }
    return (bool)$messages;
}

// Replace only the credential in a share URI. Preserve host, transport, fragment
// and (for SS 2022) the server's shared key.
function v2rotateUri($url,$before,$after) {
    if (!is_string($url) || $before==='' || $after==='') return null;
    if (str_starts_with($url,'vmess://')) {
        $json=json_decode((string)base64_decode(strtr(substr($url,8),'-_','+/'),true),true);
        if (!is_array($json) || ($json['id'] ?? '')!==$before) return null;
        $json['id']=$after;
        return 'vmess://'.base64_encode(json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    if (!preg_match('~^(ss|trojan|vless)://([^@]+)@(.+)$~Ds',$url,$m)) return null;
    [$all,$scheme,$user,$rest]=$m;
    if ($scheme!=='ss') {
        return rawurldecode($user)===$before ? $scheme.'://'.rawurlencode($after).'@'.$rest : null;
    }
    if (strpos($user,':')!==false) {
        $parts=explode(':',$user);
        if (rawurldecode(end($parts))!==$before) return null;
        $parts[count($parts)-1]=rawurlencode($after);
        $user=implode(':',$parts);
    } else {
        $plain=base64_decode(strtr(rawurldecode($user),'-_','+/'),true);
        if (!is_string($plain) || !str_ends_with($plain,':'.$before)) return null;
        $user=rtrim(strtr(base64_encode(substr($plain,0,-strlen($before)).$after),'+/','-_'),'=');
    }
    return 'ss://'.$user.'@'.$rest;
}

function v2rotateLegacyLinks($stored,$before,$after,$protocol) {
    $out=[];
    $scheme=$protocol==='shadowsocks'?'ss':$protocol;
    foreach (v2raystore_normalizeConfigLinksArray($stored) as $link) {
        if (!str_starts_with($link,$scheme.'://')) continue;
        $next=v2rotateUri($link,$before,$after);
        if ($next===null) return [];
        $out[]=$next;
    }
    return $out;
}
