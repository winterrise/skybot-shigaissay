<?php
namespace Skybot\Shiga;
defined('ABSPATH') || exit;
function skybot_bundle_valid($c){
 if(!is_array($c)||empty($c['rows']))return false;
 foreach($c['rows'] as $r)if(empty($r['name'])||empty($r['spec'])||empty($r['qty'])||!is_numeric($r['qty'])||(int)$r['qty']!=$r['qty']||$r['qty']<1)return false;
 return true;
}
if (!function_exists('skybot_bundle_snapshot')) {
add_filter('woocommerce_product_data_tabs',function($tabs){$tabs['skybot_shiga']=['label'=>'滋賀出貨內容','target'=>'skybot_shiga_panel','priority'=>80];return $tabs;});
add_action('woocommerce_product_data_panels',function(){
 global $product_object;$c=$product_object->get_meta('_skybot_bundle_config');$rows=$c['rows']??[];
 echo '<div id="skybot_shiga_panel" class="panel woocommerce_options_panel hidden"><div style="padding:20px"><h3>滋賀出貨內容（僅後台）</h3><p>組合按內容物拆列；數量為每組包數，規格為單包規格。不會顯示在商品頁。</p>';
 woocommerce_wp_text_input(['id'=>'_skybot_shiga_single_spec','label'=>'單品出貨規格','description'=>'非組合商品使用，例如 500g；填表時加在品名後方括號內。']);
 wp_nonce_field('skybot_bundle_save','skybot_bundle_nonce');
 echo '<label><input type="checkbox" name="skybot_bundle_enabled" value="1" '.checked(!empty($c['enabled']),true,false).'> 此商品為固定組合，啟用拆分</label><table class="widefat" style="margin-top:15px"><thead><tr><th>內容物名稱</th><th>單包規格</th><th>每組包數</th></tr></thead><tbody id="skybot_bundle_rows">';
 for($i=0;$i<max(3,count($rows));$i++){ $r=$rows[$i]??[];echo '<tr><td><input style="width:100%" name="skybot_part_name[]" value="'.esc_attr($r['name']??'').'"></td><td><input style="width:100%" name="skybot_part_spec[]" value="'.esc_attr($r['spec']??'').'"></td><td><input style="width:80px" type="number" min="1" step="1" name="skybot_part_qty[]" value="'.esc_attr($r['qty']??'').'"></td></tr>'; }
 echo '</tbody></table><p><button type="button" class="button" id="skybot_add_part">新增內容物</button> 清空整列可移除該項。</p><p>按右上角「更新」儲存。已成立訂單保留成立時的內容，不隨後續修改變動。</p></div></div>';
 echo '<style>#skybot_shiga_panel label{float:none;width:auto;margin:0;display:block}#skybot_shiga_panel input{float:none;box-sizing:border-box}#skybot_shiga_panel p{padding:0;margin:12px 0}#skybot_shiga_panel table{table-layout:fixed}#skybot_shiga_panel h3{margin:0 0 12px}</style>';
 echo '<script>document.getElementById("skybot_add_part").onclick=function(){var b=document.getElementById("skybot_bundle_rows"),r=b.rows[0].cloneNode(true);r.querySelectorAll("input").forEach(function(i){i.value=""});b.appendChild(r);};</script>';
});
add_action('woocommerce_admin_process_product_object',function($p){
 if(!isset($_POST['skybot_bundle_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['skybot_bundle_nonce'])),'skybot_bundle_save')||!current_user_can('edit_post',$p->get_id()))return;
 $p->update_meta_data('_skybot_shiga_single_spec',sanitize_text_field(wp_unslash($_POST['_skybot_shiga_single_spec']??'')));
 $c=['enabled'=>!empty($_POST['skybot_bundle_enabled']),'rows'=>[]];
 $names=(array)($_POST['skybot_part_name']??[]);foreach($names as $i=>$name){$name=sanitize_text_field(wp_unslash($name));$spec=sanitize_text_field(wp_unslash($_POST['skybot_part_spec'][$i]??''));$qty=wp_unslash($_POST['skybot_part_qty'][$i]??'');if($name===''&&$spec===''&&$qty==='')continue;$c['rows'][]=['name'=>$name,'spec'=>$spec,'qty'=>$qty];}
 if($c['enabled']&&!skybot_bundle_valid($c)){\WC_Admin_Meta_Boxes::add_error('滋賀組合設定未儲存：每列須填名稱、規格與正整數包數。');return;}
 $p->update_meta_data('_skybot_bundle_config',$c);
});
}
function skybot_bundle_snapshot($item){
 if($item->meta_exists('_skybot_bundle_snapshot'))return;
 $pid=$item->get_product_id();$c=get_post_meta($pid,'_skybot_bundle_config',true);
 $item->add_meta_data('_skybot_bundle_snapshot',['eligible'=>has_term('oita-wagyu','product_cat',$pid),'name'=>$item->get_name(),'single_spec'=>get_post_meta($pid,'_skybot_shiga_single_spec',true),'config'=>$c?:['enabled'=>false]],true);
}
if (!function_exists('skybot_bundle_snapshot')) {
add_action('woocommerce_checkout_create_order_line_item',function($item){skybot_bundle_snapshot($item);},20);
add_action('woocommerce_new_order_item',function($id,$item){if($item instanceof \WC_Order_Item_Product && !$item->meta_exists('_skybot_bundle_snapshot')){skybot_bundle_snapshot($item);$item->save_meta_data();}},20,2);
add_filter('woocommerce_hidden_order_itemmeta',function($keys){$keys[]='_skybot_bundle_snapshot';return $keys;});
}
