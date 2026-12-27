<?php
/**
 * Plugin Name: Order Desk
 * Description: WooCommerce order dashboard, branch management, Uber Direct tracking and printing.
 * Author: Mohammad Mohseni, Unlimited Exposure
 * Author URI: https://unlimitedexposure.com/
 * Developer: Mohammad Mohseni
 * Developer Email: 3sha.org@gmail.com
 * Development Team: Unlimited Exposure
 * Team URI: https://unlimitedexposure.com/
 * Version: 1.1.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 */
namespace OrderDesk;
defined('ABSPATH') || exit;

const VERSION = '1.1.0';
const ROLES = ['view'=>'Viewer', 'kitchen'=>'Kitchen', 'operator'=>'Operator', 'manager'=>'Branch manager'];
const PRINTS = ['kitchen'=>'Kitchen', 'customer'=>'Customer', 'label'=>'Driver label'];
const STAGES = ['new'=>'New', 'prep'=>'Preparing', 'ready'=>'Ready for pickup', 'done'=>'Handed off'];

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

function config(): array {
    return get_option('order_desk', []) + [
        'name'=>'Order Desk', 'logo'=>0, 'accent'=>'#176c56', 'interval'=>20,
        'prep'=>25, 'stale'=>5, 'footer'=>'', 'auto'=>false, 'stores'=>[], 'printing'=>[],
        'paper'=>['kitchen'=>'80','label'=>'100','customer'=>'80']
    ];
}

function branches(): array {
    static $cached;
    if (isset($cached)) return $cached;
    $list = ['main'=>'Main branch / Unassigned'];
    if (class_exists('\Uber_Direct_Stores')) {
        foreach (\Uber_Direct_Stores::fetch_stores(1, 10000)['data'] as $store) {
            $list['uber:'.$store->external_store_id] = $store->store_name;
        }
    }
    return $cached = config()['stores'] + $list;
}

function branch($order): string {
    $manual = $order->get_meta('_md_branch');
    if ($manual) return $manual;
    $store = $order->get_meta('_uber_selected_store_id');
    if ($store !== '') return 'uber:'.$store;
    foreach ($order->get_shipping_methods() as $method) {
        $key = 'shipping:'.$method->get_instance_id();
        if (isset(config()['stores'][$key])) return $key;
    }
    return 'main';
}

function access(): array {
    $list = branches();
    if (current_user_can('manage_options')) return array_fill_keys(array_keys($list), 'admin');
    $roles = get_user_meta(get_current_user_id(), 'order_desk_access', true);
    return array_intersect_key(array_intersect((array)$roles, array_keys(ROLES)), $list);
}

function role($order): string {
    return current_user_can('manage_options') ? 'admin' : (access()[branch($order)] ?? '');
}

function url(): string {
    return home_url('/order-desk/');
}

function locked(int $id, callable $callback) {
    global $wpdb;
    $key = function_exists('uber_direct_order_lock') ? uber_direct_order_lock($id) : 'md-'.md5(DB_NAME.$wpdb->prefix.$id);
    if ('1' !== (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $key))) {
        throw new \RuntimeException('This order is being updated. Please try again.');
    }
    try {
        $order = wc_get_order($id);
        if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order') {
            throw new \RuntimeException('Order unavailable.');
        }
        $order->read_meta_data(true);
        return $callback($order);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}

function record($order, string $message, string $actor = ''): void {
    $history = (array)$order->get_meta('_md_history');
    $history[] = ['at'=>time(), 'by'=>$actor ?: wp_get_current_user()->display_name, 'text'=>$message];
    $order->update_meta_data('_md_history', $history);
    $order->save_meta_data();
}

function preferences(): array {
    return (array)get_user_meta(get_current_user_id(), 'order_desk_preferences', true) + [
        'view'=>'board', 'branch'=>'', 'sound'=>false, 'dark'=>false, 'compact'=>false,
        'paper'=>'', 'printer'=>'customer', 'saved'=>[]
    ];
}

function statuses(): array {
    return [
        'wc-pending'=>'Pending payment', 'wc-processing'=>'Processing', 'wc-on-hold'=>'On hold',
        'wc-completed'=>'Completed', 'wc-cancelled'=>'Cancelled', 'wc-refunded'=>'Refunded',
        'wc-failed'=>'Failed', 'wc-checkout-draft'=>'Checkout draft'
    ] + wc_get_order_statuses();
}

function user_settings(array $params): array {
    $prefs = preferences();
    if (isset($params['saveView'])) {
        $name = sanitize_text_field($params['saveView']);
        if (!$name || count($prefs['saved']) >= 20) throw new \RuntimeException('Enter a view name. You can save up to 20 views.');
        $prefs['saved'][] = ['name'=>$name, 'filter'=>filters($params['filter'])];
    } elseif (isset($params['deleteView'])) {
        unset($prefs['saved'][absint($params['deleteView'])]);
        $prefs['saved'] = array_values($prefs['saved']);
    } else {
        foreach (['sound','dark','compact'] as $key) $prefs[$key] = !empty($params[$key]);
        $prefs['view'] = $params['view'] === 'list' ? 'list' : 'board';
        $prefs['branch'] = isset(access()[$params['branch']]) ? $params['branch'] : '';
        $prefs['paper'] = in_array($params['paper'], ['80','58','100','A4'], true) ? $params['paper'] : '';
        $prefs['printer'] = isset(PRINTS[$params['printer']]) ? $params['printer'] : 'kitchen';
    }
    update_user_meta(get_current_user_id(), 'order_desk_preferences', $prefs);
    return $prefs;
}

add_action('template_redirect', function () {
    $path = wp_parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (untrailingslashit($path) !== untrailingslashit(wp_parse_url(url(), PHP_URL_PATH))) return;
    nocache_headers();
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(url()));
        exit;
    }
    if (!access() || !function_exists('wc_get_orders')) wp_die('Dashboard access denied.', '', ['response'=>403]);
    status_header(200);
    $settings = config();
    $data = [
        'name'=>$settings['name'], 'logo'=>wp_get_attachment_image_url($settings['logo'], 'thumbnail'),
        'accent'=>$settings['accent'], 'interval'=>$settings['interval'], 'user'=>wp_get_current_user()->display_name,
        'admin'=>current_user_can('manage_options'), 'adminUrl'=>admin_url('admin.php?page=order-desk'),
        'logout'=>wp_logout_url(url()), 'ajax'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('md_desk'),
        'branches'=>array_intersect_key(branches(), access()), 'roles'=>access(), 'prefs'=>preferences(),
        'status'=>statuses(), 'stages'=>STAGES, 'prints'=>PRINTS, 'paper'=>$settings['paper'],
        'zone'=>wp_timezone_string()
    ];
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
    $asset = plugin_dir_url(__FILE__);
    ?>
    <!doctype html>
    <html lang="en" dir="ltr"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo esc_html($settings['name']); ?> | Orders</title>
    <link rel="stylesheet" href="<?php echo esc_url($asset.'desk.css?v='.VERSION); ?>">
    <link rel="stylesheet" href="<?php echo esc_url($asset.'print.css?v='.VERSION); ?>">
    </head><body>
    <div id="app"></div><dialog id="detail"></dialog><div id="toast" role="status"></div><div id="print"></div>
    <script>window.desk = <?php echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
    <script src="<?php echo esc_url($asset.'print.js?v='.VERSION); ?>"></script>
    <script src="<?php echo esc_url($asset.'desk.js?v='.VERSION); ?>"></script>
    </body></html>
    <?php
    exit;
}, 0);

add_action('wp_ajax_order_desk', function () {
    nocache_headers();
    if (!check_ajax_referer('md_desk', 'nonce', false) || !access() || !function_exists('wc_get_orders')) {
        wp_send_json_error('Your session expired or access was restricted.', 403);
    }
    $params = json_decode(wp_unslash($_POST['data'] ?? ''), true);
    if (!is_array($params)) wp_send_json_error('Invalid request.', 400);
    try {
        $result = match ($params['op'] ?? '') {
            'list','report'=>listing($params),
            'settings'=>user_settings($params),
            'detail'=>detail(wc_get_order(absint($params['id']))),
            'update','print','refresh','track','cancelDelivery'=>change($params),
            default=>throw new \RuntimeException('Invalid operation.')
        };
        wp_send_json_success($result);
    } catch (\RuntimeException $error) {
        wp_send_json_error($error->getMessage(), 409);
    } catch (\Throwable $error) {
        wp_send_json_error('Operation failed. Check the order status again.', 500);
    }
});

require __DIR__.'/orders.php';
require __DIR__.'/uber.php';
require __DIR__.'/print-templates.php';
require __DIR__.'/printing.php';
if (is_admin()) require __DIR__.'/admin.php';
