<?php
// Run only with an isolated development MariaDB. No bot secrets or network calls to Telegram.
if(PHP_SAPI!=='cli')exit;
if(!getenv('DESK_TEST_PORT'))exit("Set DESK_TEST_PORT to a local disposable MariaDB instance.\n");
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
$connection=new mysqli('127.0.0.1',getenv('DESK_TEST_USER')?:'root',getenv('DESK_TEST_PASS')?:'','',(int)getenv('DESK_TEST_PORT'));
$db='desk_test_'.bin2hex(random_bytes(6));
$connection->query("CREATE DATABASE $db CHARACTER SET utf8mb4");
register_shutdown_function(static function()use($connection,$db){$connection->query("DROP DATABASE $db");});
$connection->select_db($db);
$connection->set_charset('utf8mb4');
$connection->query("SET sql_mode=''");
chdir(dirname(__DIR__));
require 'settings/desk.php';
require 'settings/expiryQueue.php';
require 'settings/configHistory.php';
require 'settings/orderIntegrity.php';
require 'settings/paymentDelivery.php';
function v2raystore_h($s){return htmlspecialchars($s);}
function v2raystore_getSettingValue($k,$d=''){return $k==='DESK_SEARCH_123'?'123':($k==='DESK_STRICT'?'1':$d);}
function v2raystore_userPrivateButton($id,$t){return ['url'=>'tg://user?id='.$id,'text'=>$t];}
function v2raystore_inlineKeyboardJson($k){return json_encode($k);}
function sendMessage($m,$k,...$args){$GLOBALS['out']=$m;$GLOBALS['keys']=$k;}
function v2raystore_receiptCheckSettings(){return ['enabled'=>!empty($GLOBALS['strict'])];}
function v2raystore_reportBackupLastTimestamp(){return 0;}
function bot(...$a){return null;}
function jdate($f,$t,...$a){return date($f,$t);}
function v2raystore_getUsernameByUserId($id){return 'someone';}
function v2raystore_cartToCartReceiptTypeTitle($p){return 'خرید';}
function v2raystore_schemaPatchDone($s){return false;}
function v2raystore_markSchemaPatchDone($s){}
function check($b){if(!$b)throw new RuntimeException('check failed at '.debug_backtrace()[0]['line']);}
$schema=file_get_contents('createDB.php');
foreach(['users','pays','orders_list'] as $name){
    preg_match('/CREATE TABLE (?:IF NOT EXISTS )?\x60'.$name.'\x60 .*?\n\)[^"]*/s',$schema,$m);
    $connection->query($m[0]);
}
$config=file_get_contents('config.php');
foreach(['v2raystore_ensureAutoOrderColumns','v2raystore_markPayReceiptSent','v2raystore_getPayByHash','v2raystore_recoverStuckAutoProcessingOrders','v2raystore_processAutoApproveOrders'] as $fn){
    $start=strpos($config,'function '.$fn.'(');
    eval(substr($config,$start,strpos($config,"\n}",$start)-$start+2));
}
v2raystore_ensureAutoOrderColumns();
v2raystore_ensureAutoOrderColumns();
eqInit();
eqSql("ALTER TABLE pays ADD wallet_used INT DEFAULT 0, ADD wallet_quote INT DEFAULT 0");
eqSql("CREATE TABLE server_config(id INT)");
eqSql("CREATE TABLE server_info(id INT,title TEXT)");
eqSql("INSERT INTO users(userid,name,username,wallet) VALUES('123','alpha','a1234',80000),('124','beta','beta1',0)");
eqSql("INSERT INTO orders_list(userid,amount,status,expire_date,remark) VALUES('123',100,1,1,'testA'),('124',100,1,1,'testB'),('124',100,1,0,'unlimited')");
eqSql("INSERT INTO pays(hash_id,user_id,state,price,wallet_quote,type) VALUES('xyz',123,'pending',140000,80000,'BUY_SUB')");
check(v2raystore_markPayReceiptSent('xyz','pic'));
$p=v2raystore_getPayByHash('xyz');
check($p['receipt_due']>0 && $p['desk_hold']==0);
$from_id=123;$admin=123;
v2deskList('lost',0);
check(str_contains($out,'alpha')&&!str_contains($out,'beta'));
v2deskList('findpage',0);
check(str_contains($out,'xyz')&&str_contains($out,'testA')&&str_contains($out,'alpha'));
v2deskList('queue',0);
check(str_contains($out,'xyz'));
eqSql("UPDATE pays SET state='processing',approval_error_date=UNIX_TIMESTAMP()-2000");
check(v2raystore_recoverStuckAutoProcessingOrders()===1);
v2deskList('errors',0);
check(str_contains($out,'xyz'));
v2deskPay(1,'home');
v2deskHealth(0);
eqSql("UPDATE pays SET state='processing'");
check(v2raystore_finishDeferredWallet($p,0,time(),'[1]'));
check(!v2raystore_finishDeferredWallet($p,0,time(),'[1]'));
check(eqSql('SELECT wallet FROM users WHERE userid=123')->fetch_row()[0]==0);
check(str_contains(v2deskPrice(v2raystore_getPayByHash('xyz')),'140,000'));
check(v2deskRemain(['amount'=>140000])==='ثبت نشده');
check(v2deskRemain(['volume_source'=>'panel','remaining_gb'=>5])==='5 گیگ');
eqSql("INSERT INTO pays(hash_id,user_id,state,price,wallet_quote,type,receipt_file_id) VALUES('retry',123,'processing',100,50,'BUY_SUB','pic')");
$p=v2raystore_getPayByHash('retry');
check(!v2raystore_finishDeferredWallet($p,0,time(),'[2]'));
v2raystore_holdApprovalForReview('retry');
$p=v2raystore_getPayByHash('retry');
eqSql('UPDATE users SET wallet=80 WHERE userid=123');
$proof=json_decode($p['desk_settle'],true);
check(v2raystore_finishDeferredWallet($p,0,time(),'[2]',$proof));
check(!v2raystore_finishDeferredWallet($p,0,time(),'[2]',$proof));
check(eqSql('SELECT wallet FROM users WHERE userid=123')->fetch_row()[0]==30);
function v2storeSendPaymentReport(...$args){return $GLOBALS['reportOK']??false;}
function v2raystore_getOrderAdminRecipients(){return [123,124];}
function v2raystore_sendAdminPaymentPhotoToChat($chat,...$args){$GLOBALS['photos'][]=$chat;return ['ok'=>true];}
function v2raystore_buildCartToCartReceiptAdminMessage($p){return 'test';}
function v2raystore_adminReceiptKeyboardByPay($p){return null;}
$strict=true;
eqSql("INSERT INTO pays(hash_id,user_id,state,price,type) VALUES('hold',123,'pending',100,'BUY_SUB')");
check(v2raystore_markPayReceiptSent('hold','photo'));
check(v2raystore_getPayByHash('hold')['desk_hold']==1);
eqSql("UPDATE pays SET receipt_due=0");
eqSql("UPDATE pays SET receipt_due=1,desk_missing='[124]' WHERE hash_id='hold'");
v2deskDrain();v2deskDrain();
check($photos===[124]);
eqSql("UPDATE pays SET delivery_due=1,delivery_data=? WHERE hash_id='xyz'",json_encode(['attempt'=>5,'customer'=>true,'status'=>true,'report'=>false]));
check(!v2storeDeliverPayment('xyz'));
check(v2raystore_getPayByHash('xyz')['delivery_due']>time());
$reportOK=true;
eqSql("UPDATE pays SET delivery_due=1 WHERE hash_id='xyz'");
check(v2storeDeliverPayment('xyz'));
check(v2raystore_getPayByHash('xyz')['delivery_due']==0);
check(eqSql('SELECT wallet FROM users WHERE userid=123')->fetch_row()[0]==30);
eqSql("INSERT INTO desk_expired VALUES(124,1)");
v2deskList('lost',0);
check(!str_contains($out,'beta'));
function v2raystore_getAutoApproveState(){return ['enabled'=>true,'minutes'=>1];}
function v2contactDrain(){}
function v2raystore_approveSentOrderByHash($hash,$auto){$GLOBALS['called'][]=$hash;return ['ok'=>false,'message'=>'test'];}
eqSql("INSERT INTO pays(hash_id,user_id,state,price,type,sent_date) VALUES('normal',123,'sent',500,'BUY_SUB',1)");
for($i=0;$i<6;$i++){
    eqSql("UPDATE pays SET approval_error_date=1 WHERE state='sent'");
    v2raystore_processAutoApproveOrders(true,5);
}
check($called===['normal','normal','normal']);
check(v2raystore_getPayByHash('hold')['auto_tries']==0);
check(v2raystore_getPayByHash('normal')['fail_due']>0);
eqSql("INSERT INTO pays(hash_id,user_id,state,price,type,payment_method) VALUES('pure',123,'wallet_processing',20,'BUY_SUB','wallet')");
$v2raystore_wallet_attempt=['hash'=>'pure'];
$p=v2raystore_getPayByHash('pure');
check(v2raystore_finishDeferredWallet($p,0,time(),'[1]'));
check(!v2raystore_finishDeferredWallet($p,0,time(),'[1]'));
check(eqSql('SELECT wallet FROM users WHERE userid=123')->fetch_row()[0]==10);
echo "Desk MariaDB checks OK\n";
