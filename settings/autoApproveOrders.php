<?php
// اجرای سبک تأیید خودکار سفارش‌ها برای اینکه زمان‌بندی فقط وابسته به وبهوک کاربران نباشد.
// این فایل توسط ربات بعد از ثبت رسید، در پس‌زمینه اجرا می‌شود.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

$root = dirname(__DIR__);
chdir($root);

$delay = isset($argv[1]) ? intval($argv[1]) : 0;
if($delay > 0){
    // بیشتر از یک روز نگه نمی‌داریم تا پروسه اشتباهی روی سرور نماند.
    $delay = min($delay, 86400);
    sleep($delay);
}

require_once $root . '/config.php';

// Explicit recovery for a historical report; never enter the approval loop here.
if(($argv[1]??'')==='--report'){
    $hash=trim((string)($argv[2]??''));
    $pay=v2raystore_getPayByHash($hash);
    if(!$pay || $pay['state']!=='approved' || (int)$pay['delivery_due']!==0){
        exit("Payment missing, not approved or already queued.\n");
    }
    if(!v2raystore_reportIsEnabled(v2raystore_reportEventKey('payment_approved'),'on') &&
       (empty($pay['auto_approved']) || !v2raystore_reportIsEnabled(v2raystore_reportEventKey('auto_approved'),'on')))
        exit("Report disabled.\n");
    $s=$connection->prepare("UPDATE pays SET delivery_data=?,delivery_due=UNIX_TIMESTAMP() WHERE id=? AND state='approved' AND delivery_due=0");
    $data=json_encode(['status'=>true,'customer'=>true]);
    $s->bind_param('si',$data,$pay['id']);
    $s->execute();
    if($s->affected_rows!==1) exit("Report already queued.\n");
    exit(v2storeDeliverPayment($hash)?"Report sent.\n":"Report queued.\n");
}
register_shutdown_function('v2storeDrainPayments');
if(function_exists('v2raystore_processAutoApproveOrders')){
    // force=false یعنی فقط سفارش‌هایی که واقعاً زمانشان رسیده تأیید می‌شوند.
    v2raystore_processAutoApproveOrders(false, 10);
}

try{
    if(!$delay)v2raystore_setSettingValue('DESK_PAY_OK',time());
    v2deskDrain();
}catch(Throwable $e){error_log('Desk queue: '.$e->getCode());}
