<?php

namespace Skybot\Shiga;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

function skybot_shiga_rows($o) {
    $states = WC()->countries->get_states($o->get_shipping_country() ?: 'TW');
    $state = $states[$o->get_shipping_state()] ?? $o->get_shipping_state();
    $address = $o->get_shipping_postcode().' '.$state.$o->get_shipping_city().$o->get_shipping_address_1().' '.$o->get_shipping_address_2();
    $rows = [];
    foreach ($o->get_items() as $item) {
        $snap=$item->get_meta('_skybot_bundle_snapshot');
        if(!$snap && !$o->get_meta('_skybot_shiga_sent')){skybot_bundle_snapshot($item);$item->save_meta_data();$snap=$item->get_meta('_skybot_bundle_snapshot');}
        if($snap ? empty($snap['eligible']) : (!$item->get_product_id() || !has_term('oita-wagyu','product_cat',$item->get_product_id()))) continue;
        $base=[wp_date('Ymd',$o->get_date_created()->getTimestamp(),new DateTimeZone('Asia/Taipei')),trim($o->get_shipping_last_name().$o->get_shipping_first_name()),$o->get_shipping_phone() ?: $o->get_billing_phone(),trim($address)];
        $c=$snap['config']??[];
        if(!empty($c['enabled'])){
            if(!skybot_bundle_valid($c))throw new RuntimeException('bundle_configuration_missing_product_'.$item->get_product_id());
            foreach($c['rows'] as $part){$rows[]=array_merge($base,[$part['name'].'('.$part['spec'].')',(int)$part['qty']*$item->get_quantity(),'']);}
        }else $rows[]=array_merge($base,[$item->get_name().(($spec=$snap['single_spec']??get_post_meta($item->get_product_id(),'_skybot_shiga_single_spec',true))?'('.$spec.')':''),$item->get_quantity(),'']);
    }
    return $rows;
}
function skybot_shiga_http($method, $url, $body, $token = '') {
    $args = ['method'=>$method,'timeout'=>35,'headers'=>[]];
    $args['redirection'] = 0;
    if ($token) $args['headers']['Authorization']='Bearer '.$token;
    if ($body !== null) { $args['headers']['Content-Type']='application/json'; $args['body']=wp_json_encode($body); }
    $r=wp_remote_request($url,$args);
    if (is_wp_error($r)) throw new RuntimeException('network_error');
    $code=wp_remote_retrieve_response_code($r);
    if ($code<200 || $code>=300) throw new RuntimeException('google_http_'.$code);
    $data = json_decode(wp_remote_retrieve_body($r), true);
    if ($code !== 204 && !is_array($data)) throw new RuntimeException('google_invalid_response');
    return $data ?: [];
}
function skybot_shiga_token() {
    $cfg=get_option('google_sheet_configs',[]);
    $key=json_decode($cfg['service_json'] ?? '',true);
    if (!$key || empty($key['private_key']) || empty($key['client_email'])) throw new RuntimeException('credential_missing');
    $b64=function($s){return rtrim(strtr(base64_encode($s),'+/','-_'),'=');};
    $t=time();
    $jwt=$b64('{"alg":"RS256","typ":"JWT"}').'.'.$b64(wp_json_encode(['iss'=>$key['client_email'],'scope'=>'https://www.googleapis.com/auth/spreadsheets','aud'=>'https://oauth2.googleapis.com/token','iat'=>$t,'exp'=>$t+3600]));
    if (!openssl_sign($jwt,$sig,$key['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('signing_failed');
    $r=wp_remote_post('https://oauth2.googleapis.com/token',['timeout'=>30,'redirection'=>0,'body'=>['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt.'.'.$b64($sig)]]);
    if (is_wp_error($r) || wp_remote_retrieve_response_code($r)!==200) throw new RuntimeException('token_failed');
    $data=json_decode(wp_remote_retrieve_body($r),true);
    if (empty($data['access_token'])) throw new RuntimeException('token_missing');
    return $data['access_token'];
}
function skybot_tracking_numbers($raw) {
    $raw=trim((string)$raw);
    if($raw==='') return [];
    $tokens=preg_split('/[\s,，、;；]+/u',$raw,-1,PREG_SPLIT_NO_EMPTY);
    $out=[];
    foreach($tokens as $n){
        $n=str_replace(['-','－'],'',$n);
        if(!preg_match('/^[0-9]{10,12}$/D',$n)) throw new RuntimeException('invalid_tracking_format');
        $out[]=$n;
    }
    $out=array_values(array_unique($out));sort($out);return $out;
}
function skybot_tracking_extract($rows,$oid,$expected,$anchor) {
    $found=[];$numbers=[];
    foreach($rows as $i=>$row){
        $cells=$row['values'] ?? [];
        $note=$cells[4]['note'] ?? '';
        if(!preg_match('/^WP #([0-9]+)(?:\r?\n|$)/',$note,$m) || (int)$m[1]!==$oid) continue;
        $found[]=$i;
        foreach(skybot_tracking_numbers($cells[8]['formattedValue'] ?? '') as $n) $numbers[]=$n;
    }
    if(count($found)!==$expected || !$found || $found[0]!==$anchor) throw new RuntimeException('order_row_mapping_mismatch');
    $numbers=array_values(array_unique($numbers));sort($numbers);return $numbers;
}
function skybot_tracking_observe($previous,$numbers,$now) {
    $fingerprint=hash('sha256',implode(',', $numbers));
    if(($previous['hash'] ?? '')!==$fingerprint) return ['hash'=>$fingerprint,'first'=>$now,'ready'=>false];
    return ['hash'=>$fingerprint,'first'=>$previous['first'],'ready'=>$now-(int)$previous['first']>=240];
}
function skybot_tracking_attention($id,$code,$o=null){
    $items=get_option('skybot_tracking_attention',[]);$new=($items[$id]['code'] ?? '')!==$code;
    $items[$id]=['code'=>$code,'at'=>time()];update_option('skybot_tracking_attention',$items,false);
    if($new && $o) $o->add_order_note('滋賀出貨回填需人工確認：'.$code.'。為避免重複，系統未自動重寄通知。');
}

function dispatch_orders($id, $mode, callable $api) {
    try {
        global $wpdb;
        $keys=$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT 30",$wpdb->esc_like('skybot_shiga_queue_').'%'));
        if (!$keys) { delete_option('skybot_shiga_last_error'); return; }
        $sheets=$api('GET','?fields=sheets.properties')['sheets'] ?? [];
        $failures=0;
        foreach($keys as $key) {
            if (!get_option(ENABLED)) return;
            $oid=(int)substr($key,strlen('skybot_shiga_queue_'));
            try {
                $o=wc_get_order($oid);
                if (!$o || !$o->get_date_created() || $o->get_date_created()->getTimestamp()<(int)get_option('skybot_shiga_enabled_since') || !$o->has_status('processing') || !$o->get_date_paid()) { delete_option($key); continue; }
                if(!empty($mode['enabled'])) {
                    if($o->get_date_created()->getTimestamp()<(int)$mode['since']) { continue; }
                } elseif($o->get_meta('_skybot_shiga_test')) { continue; }
                $q=get_option($key);
                $stamp=(int)($q['queued'] ?? 0);
                if (!$stamp) { delete_option($key); continue; }
                $month=(new DateTimeImmutable('@'.$stamp))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m');
                $marker='skybot:'.$oid;
                $found=$api('POST','/developerMetadata:search',['dataFilters'=>[['developerMetadataLookup'=>['metadataKey'=>'skybot_order','metadataValue'=>$marker]]]]);
                $markers = $found['matchedDeveloperMetadata'] ?? [];
                if ($markers) {
                    if (count($markers) !== 1) throw new RuntimeException('duplicate_order_marker');
                    $location = $markers[0]['developerMetadata']['location']['dimensionRange'] ?? [];
                    $matches = array_values(array_filter($sheets, static function ($entry) use ($location) {
                        return isset($location['sheetId']) && $entry['properties']['sheetId'] === $location['sheetId'];
                    }));
                    if (count($matches) !== 1 || ($location['dimension'] ?? '') !== 'ROWS') throw new RuntimeException('order_marker_location_invalid');
                    $o->update_meta_data('_skybot_shiga_sent', [
                        'tab' => $matches[0]['properties']['title'],
                        'spreadsheet_id' => $id,
                        'test' => !empty($mode['enabled']),
                        'reconciled' => true,
                    ]);
                    if (!empty($mode['enabled'])) $o->update_meta_data('_skybot_shiga_test', true);
                    $o->save();
                    delete_option($key);
                    continue;
                }
                $matches = array_values(array_filter($sheets, static function ($entry) use ($month) {
                    return month_key($entry['properties']['title']) === $month;
                }));
                if (count($matches) !== 1) throw new RuntimeException('month_tab_missing_or_ambiguous');
                $sheet = $matches[0]['properties'];
                $sid = $sheet['sheetId'];
                $rows=skybot_shiga_rows($o);
                if (!$rows) { delete_option($key); continue; }
                $range="'".str_replace("'","''",$sheet['title'])."'!A:K";
                $values=$api('GET','/values/'.rawurlencode($range))['values'] ?? [];
                if(($values[0][9]??'')==='網站訂單編號')$values[0][9]='訂單編號';
                if(($values[0] ?? [])!==headers()) throw new RuntimeException('header_mismatch');
                $start=1;
                foreach($values as $i=>$row) { if($i && (count(array_filter(array_slice($row,0,7),function($v){return $v!=='' && $v!==null;})) || !empty($row[8]) || !empty($row[9]) || !empty($row[10]))) $start=$i+1; }
                $data=[];
                foreach($rows as $row) { $cells=[]; foreach(array_slice($row,0,6) as $i=>$v) $cells[]=['userEnteredValue'=>[$i===5?'numberValue':'stringValue'=>$i===5?(float)$v:(string)$v]];
                    $cells[4]['note']='WP #'.$oid.($o->get_customer_note()?"\n".$o->get_customer_note():''); $data[]=['values'=>$cells]; }
                $req=[];
                $needed=$start+count($rows);
                if($needed>$sheet['gridProperties']['rowCount']) $req[]=['appendDimension'=>['sheetId'=>$sid,'dimension'=>'ROWS','length'=>$needed-$sheet['gridProperties']['rowCount']]];
                $req[]=['updateCells'=>['start'=>['sheetId'=>$sid,'rowIndex'=>$start,'columnIndex'=>0],'rows'=>$data,'fields'=>'userEnteredValue,note']];
                $orderCells = array_fill(0, count($rows), [
                    'values' => [
                        ['userEnteredValue' => ['stringValue' => (string) $o->get_order_number()]],
                        ['userEnteredValue' => ['stringValue' => '天柏購物網']],
                    ],
                ]);
                $req[]=['updateCells'=>['start'=>['sheetId'=>$sid,'rowIndex'=>$start,'columnIndex'=>9],'rows'=>$orderCells,'fields'=>'userEnteredValue']];
                $req[]=['createDeveloperMetadata'=>['developerMetadata'=>['metadataKey'=>'skybot_order','metadataValue'=>$marker,'visibility'=>'DOCUMENT','location'=>['dimensionRange'=>['sheetId'=>$sid,'dimension'=>'ROWS','startIndex'=>$start,'endIndex'=>$start+1]]]]];
                // Atomic write+marker: retry after a lost response checks marker first.
                $api('POST',':batchUpdate',['requests'=>$req]);
                $o->update_meta_data('_skybot_shiga_sent',['tab'=>$sheet['title'],'spreadsheet_id'=>$id,'test'=>!empty($mode['enabled']),'row'=>$start+1,'count'=>count($rows)]); if(!empty($mode['enabled']))$o->update_meta_data('_skybot_shiga_test',true); $o->save();
                $o->add_order_note((!empty($mode['enabled'])?'【測試表】':'').'已同步滋賀出貨表：'.$sheet['title'].'，數量以包／組計。');
                delete_option($key);
            } catch(Throwable $e) { $failures++; update_option('skybot_shiga_last_error',['order'=>$oid,'code'=>error_code($e),'at'=>time()],false); }
        }
        if(!$failures) delete_option('skybot_shiga_last_error');
    } catch(Throwable $e) { update_option('skybot_shiga_last_error',['code'=>error_code($e),'at'=>time()],false); }
}

function import_tracking($sheetId, $mode, callable $api) {
    try{
        $since=(int)get_option('skybot_shiga_enabled_since');
        if(!$since) throw new RuntimeException('outgoing_sync_not_enabled');
        $md=$api('POST','/developerMetadata:search',['dataFilters'=>[['developerMetadataLookup'=>['metadataKey'=>'skybot_order']]]]);
        $markers=[];
        foreach($md['matchedDeveloperMetadata'] ?? [] as $item){
            $d=$item['developerMetadata'];if(preg_match('/^skybot:([0-9]+)$/',$d['metadataValue'] ?? '',$m)) $markers[(int)$m[1]][]=$d['location']['dimensionRange'] ?? [];
        }
        $cache=[];$page=1;
        do{
            $orders=wc_get_orders(['limit'=>100,'page'=>$page++,'orderby'=>'ID','order'=>'ASC','date_created'=>'>='.$since,'status'=>['processing','completed']]);
            foreach($orders as $o){
                if (!get_option(ENABLED)) return;
                $sent=$o->get_meta('_skybot_shiga_sent');if(!is_array($sent) || empty($sent['tab'])) continue;
                if(($sent['spreadsheet_id'] ?? '')!==$sheetId) continue;
                if(!empty($mode['enabled']) && ($o->get_date_created()->getTimestamp()<(int)$mode['since'])) continue;
                if(empty($mode['enabled']) && $o->get_meta('_skybot_shiga_test')) continue;
                $oid=$o->get_id();
                try{
                    if(!$o->get_date_paid()) throw new RuntimeException('payment_not_confirmed');
                    $marker=$markers[$oid] ?? [];
                    if(count($marker)!==1 || ($marker[0]['dimension'] ?? '')!=='ROWS') throw new RuntimeException('missing_or_duplicate_order_marker');
                    $anchor=$marker[0]['startIndex'];$sid=$marker[0]['sheetId'];$title=$sent['tab'];
                    if(!isset($cache[$title])){
                        $range="'".str_replace("'","''",$title)."'!A:I";
                        $sheet=$api('GET','?ranges='.rawurlencode($range).'&includeGridData=true&fields=sheets(properties(sheetId,title),data(rowData(values(formattedValue,note))))');
                        $s=$sheet['sheets'][0] ?? [];if(($s['properties']['sheetId'] ?? -1)!==$sid) throw new RuntimeException('sheet_identity_mismatch');
                        $rows=$s['data'][0]['rowData'] ?? [];
                        if(($rows[0]['values'][8]['formattedValue'] ?? '')!=='黑貓單號回填') throw new RuntimeException('tracking_header_mismatch');
                        $cache[$title]=$rows;
                    }
                    $row_count = (int) ($sent['count'] ?? 0);
                    if (!$row_count) $row_count = count(skybot_shiga_rows($o));
                    $numbers = skybot_tracking_extract($cache[$title], $oid, $row_count, $anchor);
                    if(!$numbers){continue;}
                    $hash=hash('sha256',implode(',',$numbers));$key=(!empty($mode['enabled'])?'skybot_tracking_test_delivery_':'skybot_tracking_delivery_').$oid;
                    $delivery=get_option($key);
                    if($delivery){
                        if(($delivery['hash'] ?? '')!==$hash){skybot_tracking_attention($oid,'tracking_changed_after_notification',$o);}
                        elseif(($delivery['state'] ?? '')!=='sent')skybot_tracking_attention($oid,'notification_'.$delivery['state'],$o);
                        continue;
                    }
                    // An existing tracking number may have been notified by legacy/manual flow.
                    if(trim((string)$o->get_meta('wmp_shipping_no'))!=='') throw new RuntimeException('existing_tracking_requires_review');

                    $ob=skybot_tracking_observe($o->get_meta('_skybot_tracking_observed'),$numbers,time());
                    $o->update_meta_data('_skybot_tracking_observed',$ob);$o->save();
                    if(!$ob['ready']){continue;}
                    $email=WC()->mailer()->get_emails()['WC_Email_Customer_Completed_Order'] ?? null;
                    if(!$email || $email->get_option('enabled')!=='yes' || !is_email($o->get_billing_email())) throw new RuntimeException('notification_not_configured');
                    // Unique DB option is the durable at-most-once reservation. A crash or
                    // uncertain provider response requires review, never an automatic retry.
                    if(!add_option($key,['state'=>'sending','hash'=>$hash,'at'=>time()],'',false)) continue;
                    $o->update_meta_data('wmp_shipping_no',implode("\n",$numbers));
                    $o->update_meta_data('_skybot_tracking_delivery',['state'=>'sending','at'=>time()]);$o->save();
                    $o->add_order_note('滋賀已回填黑貓單號：'.implode('、',$numbers).'。準備寄出出貨通知；訂單狀態不變更。');
                    try {
                        do_action('skybot_shiga_tracking_saved', $oid, $numbers);
                    } catch (Throwable $error) {
                        error_log('Skybot Shiga tracking event: ' . error_code($error));
                    }
                    $result=null;
                    $capture=function($ok,$id,$instance)use(&$result,$oid){if($id==='customer_completed_order' && $instance->object && $instance->object->get_id()===$oid)$result=(bool)$ok;};
                    add_action('woocommerce_email_sent',$capture,PHP_INT_MAX,3);
                    $GLOBALS['skybot_tracking_sending']=$oid;
                    try{$email->trigger($oid,$o);}finally{unset($GLOBALS['skybot_tracking_sending']);remove_action('woocommerce_email_sent',$capture,PHP_INT_MAX);}
                    $state=$result===true?'sent':($result===false?'failed':'unknown');
                    $record=['state'=>$state,'hash'=>$hash,'at'=>time()];update_option($key,$record,false);
                    $o->update_meta_data('_skybot_tracking_delivery',$record);$o->save();
                    $o->add_order_note($state==='sent'?'出貨通知已交由寄信服務送出。系統已鎖定，排程不會重寄。':'出貨通知未確認成功，已停止自動重寄，請人工核對郵件紀錄。');
                    if($state!=='sent')skybot_tracking_attention($oid,'notification_'.$state);

                }catch(Throwable $e){skybot_tracking_attention($oid,error_code($e),$o);}
            }
        }while(count($orders)===100);
        clear_tracking_worker_attention();
    }catch(Throwable $e){skybot_tracking_attention('worker',error_code($e));}
}
