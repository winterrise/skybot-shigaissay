<?php

namespace Skybot\Shiga;
// Preserve confirmed supplier tracking when stale order objects/forms save a blank.
if (!defined('ABSPATH')) exit;
$legacy_tracking_file = WPMU_PLUGIN_DIR . '/skybot-tracking-persistence.php';
if (!in_array($legacy_tracking_file, get_included_files(), true)) {
add_action('woocommerce_before_order_object_save',function($order){
    if(!$order->get_id())return;
    $n=trim((string)$order->get_meta('wmp_shipping_no'));
    if($n!=='' && $order->get_meta('_skybot_shiga_sent'))$order->update_meta_data('_skybot_tracking_confirmed_number',$n);
    elseif($n==='' && $order->get_meta('_skybot_tracking_confirmed_number'))$order->update_meta_data('wmp_shipping_no',$order->get_meta('_skybot_tracking_confirmed_number'));
},999);
add_filter('update_post_metadata',function($check,$id,$key,$value){
    if($key==='wmp_shipping_no' && trim((string)$value)==='' && get_post_meta($id,'_skybot_tracking_confirmed_number',true)!=='')return false;
    return $check;
},999,4);
add_filter('update_post_metadata_by_mid',function($check,$mid,$value,$key){
    $m=get_metadata_by_mid('post',$mid);
    if($m && $m->meta_key==='wmp_shipping_no' && trim((string)$value)==='' && get_post_meta($m->post_id,'_skybot_tracking_confirmed_number',true)!=='')return false;
    return $check;
},999,4);
add_action('woocommerce_admin_order_data_after_shipping_address',function($order){
    $n=$order->get_meta('wmp_shipping_no');if($n!=='')echo '<p><strong>黑貓託運單號：</strong><br>'.nl2br(esc_html($n)).'</p>';
});
}

add_filter('woocommerce_email_enabled_customer_completed_order', function ($enabled, $order) {
    if (!get_option(ENABLED) || !$order instanceof \WC_Order || !$order->get_meta('_skybot_shiga_sent')) {
        return $enabled;
    }

    return $enabled && (int) ($GLOBALS['skybot_tracking_sending'] ?? 0) === $order->get_id();
}, PHP_INT_MAX, 2);
