<?php
/**
 * Plugin Name: 天柏滋賀出貨同步
 * Description: 將 WooCommerce 已付款訂單同步至滋賀試算表，回填黑貓單號並發送出貨信。
 * Version: 0.2.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

namespace Skybot\Shiga;

use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

require_once __DIR__ . '/sheets.php';
require_once __DIR__ . '/workers.php';
require_once __DIR__ . '/bundles.php';
require_once __DIR__ . '/tracking-compatibility.php';

const ENABLED = 'skybot_shiga_sync_plugin_enabled';
const STATUS = 'skybot_shiga_sync_plugin_status';
const ACTION = 'skybot_shiga_sync_plugin_tick';
const GROUP = 'skybot-shiga-sync';
const PAGE = 'skybot-shiga-sync';

add_action('woocommerce_payment_complete', __NAMESPACE__ . '\enqueue_order', 30);
add_action('woocommerce_order_status_processing', __NAMESPACE__ . '\enqueue_order', 30);
add_action(ACTION, __NAMESPACE__ . '\process_sync');
add_action('admin_menu', __NAMESPACE__ . '\register_settings_page');
add_action('admin_init', __NAMESPACE__ . '\ensure_schedule');
add_action('admin_post_skybot_shiga_sync_settings', __NAMESPACE__ . '\save_settings');
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\pause_sync');

function enqueue_order($order_id) {
    if (!get_option(ENABLED) || !function_exists('wc_get_order')) {
        return;
    }

    $since = (int) get_option('skybot_shiga_enabled_since', 0);
    $order = wc_get_order($order_id);
    if (!$since || !$order || !$order->get_date_created()
        || $order->get_date_created()->getTimestamp() < $since
        || !$order->has_status('processing') || !$order->get_date_paid()
        || $order->get_meta('_skybot_shiga_sent')) {
        return;
    }

    add_option('skybot_shiga_queue_' . (int) $order_id, ['queued' => time()], '', false);
}

function ensure_schedule() {
    if (get_option(ENABLED) && function_exists('as_has_scheduled_action')
        && did_action('action_scheduler_init') && !as_has_scheduled_action(ACTION, [], GROUP)) {
        as_schedule_recurring_action(time() + 60, 300, ACTION, [], GROUP, true);
    }
}

function pause_sync() {
    update_option(ENABLED, 0, false);
    if (function_exists('as_unschedule_all_actions') && did_action('action_scheduler_init')) {
        as_unschedule_all_actions(ACTION, [], GROUP);
    }
}

function error_code(Throwable $error) {
    $message = $error->getMessage();
    return preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $message) ? $message : 'unexpected_worker_error';
}

function clear_tracking_worker_attention() {
    $items = get_option('skybot_tracking_attention', []);
    if (is_array($items) && isset($items['worker'])) {
        unset($items['worker']);
        update_option('skybot_tracking_attention', $items, false);
    }
}

function check_site() {
    if (!function_exists('wc_get_order') || !function_exists('as_has_scheduled_action')
        || !did_action('action_scheduler_init')) {
        throw new RuntimeException('woocommerce_scheduler_unavailable');
    }


    if (!function_exists('openssl_sign')) {
        throw new RuntimeException('openssl_missing');
    }

    if (!(int) get_option('skybot_shiga_enabled_since', 0)) {
        throw new RuntimeException('outgoing_sync_not_enabled');
    }
}

function sync_lock_name() {
    global $wpdb;
    return 'shiga_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 48);
}

function process_sync() {
    if (!get_option(ENABLED)) {
        return;
    }

    global $wpdb;
    $lock_name = sync_lock_name();
    $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
    if ((string) $acquired !== '1') {
        if ($acquired === null) {
            update_option(STATUS, ['at' => time(), 'code' => 'worker_lock_unavailable'], false);
        }
        return;
    }

    try {
        if (!get_option(ENABLED)) {
            return;
        }
        check_site();
        $mode = get_option('skybot_shiga_test_mode', []);
        $id = destination($mode);
        $token = skybot_shiga_token();
        $api = static function ($method, $path, $body = null) use ($id, $token) {
            return skybot_shiga_http($method, 'https://sheets.googleapis.com/v4/spreadsheets/' . $id . $path, $body, $token);
        };

        $monthly_code = '';
        try {
            ensure_month($id, $api);
        } catch (Throwable $error) {
            $monthly_code = error_code($error);
        }

        if (get_option(ENABLED)) {
            dispatch_orders($id, $mode, $api);
        }
        if (get_option(ENABLED)) {
            import_tracking($id, $mode, $api);
        }
        update_option(STATUS, ['at' => time(), 'monthly' => $monthly_code], false);
    } catch (Throwable $error) {
        update_option(STATUS, ['at' => time(), 'code' => error_code($error)], false);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
    }
}

function register_settings_page() {
    add_submenu_page('woocommerce', '滋賀出貨同步', '滋賀出貨同步', 'manage_woocommerce', PAGE, __NAMESPACE__ . '\render_settings');
}

function render_settings() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('權限不足。');
    }

    $enabled = (bool) get_option(ENABLED);
    $test_mode = !empty(get_option('skybot_shiga_test_mode', [])['enabled']);
    $destinations = sheet_destinations();
    $status = get_option(STATUS, []);
    $last_dispatch = get_option('skybot_shiga_last_error', []);
    $attention = get_option('skybot_tracking_attention', []);
    $counts = is_array($attention) ? count($attention) : 0;
    $result = isset($_GET['shiga_result']) ? sanitize_key(wp_unslash($_GET['shiga_result'])) : '';
    ?>
    <div class="wrap">
        <h1>滋賀出貨同步</h1>
        <?php if ($result) { ?>
            <p>操作結果 <code><?php echo esc_html($result); ?></code></p>
        <?php } ?>
        <p>排程狀態：<?php echo $enabled ? '已啟用，每五分鐘檢查' : '暫停'; ?></p>
        <p>暫停時會停止新訂單入列與後續背景工作。已開始的單筆作業可能仍會完成，原有待送紀錄會保留。</p>
        <p>目的地模式：<?php echo $test_mode ? '測試表' : '正式表'; ?></p>
        <h2>Google 試算表連結</h2>
        <p>貼上完整的 Google 試算表連結。使用中的模式須先設定連結。請將試算表授予現有 Google 服務帳戶編輯權限。</p>
        <?php if ($enabled) { ?>
            <p>暫停同步後才能變更連結。</p>
        <?php } ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="skybot_shiga_sync_settings">
            <?php wp_nonce_field('skybot_shiga_sync_settings'); ?>
            <fieldset <?php disabled($enabled); ?>>
                <?php foreach (['production' => '正式表', 'test' => '測試表'] as $key => $label) {
                    $prefix = 'https://docs.google.com/spreadsheets/d/';
                    $value = $destinations[$key] ? $prefix . $destinations[$key] . '/edit' : '';
                    $placeholder = $prefix . 'SPREADSHEET_ID/edit';
                    ?>
                    <p><label for="shiga-sheet-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                        <input id="shiga-sheet-<?php echo esc_attr($key); ?>" name="sheet_<?php echo esc_attr($key); ?>"
                            type="url" class="large-text" value="<?php echo esc_attr($value); ?>"
                            placeholder="<?php echo esc_attr($placeholder); ?>"></p>
                <?php } ?>
                <button class="button button-primary" type="submit" name="command" value="save_sheets">儲存試算表連結</button>
            </fieldset>
        </form>
        <p>最近執行：<?php echo empty($status['at']) ? '尚未執行' : esc_html(wp_date('Y-m-d H:i:s', (int) $status['at'], new \DateTimeZone('Asia/Taipei'))); ?></p>
        <?php foreach (['執行' => $status['code'] ?? '', '每月開表' => $status['monthly'] ?? '', '送單' => $last_dispatch['code'] ?? ''] as $label => $code) {
            if ($code) { ?>
                <p><?php echo esc_html($label); ?>：<code><?php echo esc_html($code); ?></code></p>
            <?php }
        } ?>
        <p>單號回填待確認：<?php echo esc_html((string) $counts); ?> 筆。請查看對應訂單的備註。</p>
        <p>啟用前，請確認舊 cPanel 的送單、建分頁與回填排程已停止，並先在測試環境驗證。</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="skybot_shiga_sync_settings">
            <?php wp_nonce_field('skybot_shiga_sync_settings'); ?>
            <button class="button" type="submit" name="command" value="check">唯讀驗證 Google 連線</button>
            <?php if ($enabled) { ?>
                <button class="button" type="submit" name="command" value="pause">暫停同步</button>
            <?php } else { ?>
                <button class="button button-primary" type="submit" name="command" value="enable">啟用同步</button>
            <?php } ?>
        </form>
    </div>
    <?php
}

function save_sheet_destinations() {
    global $wpdb;
    $destinations = [];
    foreach (['production', 'test'] as $key) {
        if (!isset($_POST['sheet_' . $key]) || !is_string($_POST['sheet_' . $key])) {
            throw new RuntimeException('invalid_sheet_url');
        }
        $destinations[$key] = sheet_id_from_url(wp_unslash($_POST['sheet_' . $key]));
    }
    if ($destinations['production'] !== '' && $destinations['production'] === $destinations['test']) {
        throw new RuntimeException('sheet_destinations_must_differ');
    }

    $lock_name = sync_lock_name();
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)) !== '1') {
        throw new RuntimeException('worker_busy');
    }
    try {
        if (get_option(ENABLED)) {
            throw new RuntimeException('pause_sync_before_changing_sheet');
        }
        $key = empty(get_option('skybot_shiga_test_mode', [])['enabled']) ? 'production' : 'test';
        $previous = configured_sheet_id($key, sheet_destinations());
        if ($previous === '') {
            $previous = get_option('google_sheet_configs', [])['spreadsheet_id_shiga'] ?? '';
        }
        if (configured_sheet_id($key, $destinations) !== $previous) {
            $pending = $wpdb->get_var($wpdb->prepare(
                "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1",
                $wpdb->esc_like('skybot_shiga_queue_') . '%'
            ));
            if ($pending || $wpdb->last_error) {
                throw new RuntimeException('resolve_queued_orders_before_changing_sheet');
            }
        }
        update_option('skybot_shiga_sheet_destinations', $destinations, false);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
    }
}

function save_settings() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('權限不足。');
    }
    check_admin_referer('skybot_shiga_sync_settings');

    try {
        $command = isset($_POST['command']) ? sanitize_key(wp_unslash($_POST['command'])) : '';
        switch ($command) {
            case 'save_sheets':
                save_sheet_destinations();
                $result = 'sheet_destinations_saved';
                break;
            case 'pause':
                pause_sync();
                $result = 'paused';
                break;
            case 'enable':
            case 'check':
                check_site();
                $id = destination();
                skybot_shiga_http('GET', 'https://sheets.googleapis.com/v4/spreadsheets/' . $id . '?fields=spreadsheetId', null, skybot_shiga_token());

                if ($command === 'enable') {
                    global $wpdb;
                    $lock_name = sync_lock_name();
                    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name)) !== '1') {
                        throw new RuntimeException('worker_busy');
                    }
                    try {
                        if (destination() !== $id) {
                            throw new RuntimeException('destination_changed');
                        }
                        update_option(ENABLED, 1, false);
                        ensure_schedule();
                        if (!as_has_scheduled_action(ACTION, [], GROUP)) {
                            pause_sync();
                            throw new RuntimeException('schedule_creation_failed');
                        }
                    } finally {
                        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
                    }
                }

                $result = $command === 'enable' ? 'enabled' : 'connection_ok';
                break;
            default:
                $result = 'invalid_command';
        }
    } catch (Throwable $error) {
        $result = error_code($error);
    }

    wp_safe_redirect(add_query_arg(['page' => PAGE, 'shiga_result' => $result], admin_url('admin.php')));
    exit;
}
