<?php
namespace OrderDesk;
defined('ABSPATH') || exit;

add_action('admin_menu', function () {
    add_menu_page('Orders', 'Order Desk', 'manage_options', 'order-desk', __NAMESPACE__.'\admin', 'dashicons-clipboard', 56);
});

add_action('admin_enqueue_scripts', function ($page) {
    if ($page !== 'toplevel_page_order-desk') return;
    wp_enqueue_media();
    wp_enqueue_script('md-admin', plugin_dir_url(__FILE__).'admin.js', ['jquery'], VERSION, true);
    if (($_GET['tab'] ?? '') === 'templates') {
        wp_enqueue_style('od-print', plugin_dir_url(__FILE__).'print.css', [], VERSION);
        wp_enqueue_script('od-print', plugin_dir_url(__FILE__).'print.js', [], VERSION, true);
    }
});

function shipping_instances(): array {
    $instances = [];
    $zones = \WC_Shipping_Zones::get_zones();
    $zones[] = ['zone_name'=>'Other regions','shipping_methods'=>(new \WC_Shipping_Zone(0))->get_shipping_methods()];
    foreach ($zones as $zone) {
        foreach ($zone['shipping_methods'] as $method) {
            if ($method->id === 'uber_direct') continue;
            $instances['shipping:'.$method->instance_id] = $zone['zone_name'].' · '.$method->get_title().' #'.$method->instance_id;
        }
    }
    return $instances;
}

function save_admin(string $tab): string {
    check_admin_referer('md_admin');
    $data = wp_unslash($_POST);
    $settings = config();
    $notice = 'Settings saved.';
    if ($tab === 'access') {
        $user = absint($data['user']);
        if (!get_user_by('id', $user) || user_can($user, 'manage_options')) return 'Administrators have access to all branches.';
        $roles = [];
        foreach (branches() as $key=>$name) {
            $role = $data['role'][$key] ?? '';
            if (isset(ROLES[$role])) $roles[$key] = $role;
        }
        update_user_meta($user, 'order_desk_access', $roles);
        return $notice;
    }
    if ($tab === 'templates') {
        $type = sanitize_key($data['template_type'] ?? '');
        if (!isset(PRINTS[$type])) return 'Choose a print template.';
        $settings['templates'][$type] = sanitize_template($type, $data);
        $settings['paper'][$type] = paper($data['paper'] ?? '');
        if ($type === 'customer') $settings['footer'] = $settings['templates'][$type]['footer'];
    }
    if ($tab === 'general') {
        $settings['name'] = sanitize_text_field($data['name']) ?: 'Order Desk';
        $settings['logo'] = absint($data['logo']);
        $settings['accent'] = sanitize_hex_color($data['accent']) ?: '#176c56';
        $settings['auto'] = isset($data['auto']);
        foreach (['interval'=>[10,120],'prep'=>[1,240],'stale'=>[1,120]] as $key=>[$min,$max]) {
            $settings[$key] = max($min, min($max, absint($data[$key])));
        }
    }
    if ($tab === 'branches') {
        $key = $data['branch'] ?? '';
        $name = sanitize_text_field($data['name'] ?? '');
        if ($key === 'new' && $name) {
            $key = 'store:'.wp_generate_uuid4();
        } elseif (!isset(branches()[$key]) && !isset(shipping_instances()[$key])) {
            return 'Select a branch.';
        }
        if ($name) $settings['stores'][$key] = $name;
        $print = $settings['printing'][$key] ?? [];
        $print['auto'] = isset($data['auto']);
        foreach (PRINTS as $type=>$label) $print[$type] = paper($data[$type]);
        if (isset($data['token'])) {
            $token = wp_generate_password(48, false);
            $print['token'] = hash('sha256', $token);
            $notice = 'Copy the print key now. The previous key has been revoked. '.$token;
        }
        $settings['printing'][$key] = $print;
        $_GET['branch'] = $key;
    }
    update_option('order_desk', $settings, false);
    return $notice;
}

function paper($value): string {
    return in_array($value, ['80','58','100','A4'], true) ? $value : '80';
}

function paper_fields(array $values): void {
    foreach (PRINTS as $key=>$label) {
        echo '<label>'.esc_html($label).' <select name="'.esc_attr($key).'">';
        foreach (['58','80','100','A4'] as $size) {
            echo '<option '.selected($values[$key], $size, false).'>'.esc_html($size).'</option>';
        }
        echo '</select></label> ';
    }
}

function admin(): void {
    if (!current_user_can('manage_options') || !function_exists('wc_get_orders')) return;
    $tabs = ['general'=>'General','templates'=>'Print templates','branches'=>'Branches and printers','access'=>'User access'];
    $tab = sanitize_key($_GET['tab'] ?? 'general');
    if (!isset($tabs[$tab])) $tab = 'general';
    $notice = isset($_POST['md_save']) ? save_admin($tab) : '';
    $settings = config();
    $list = branches();
    $key = wp_unslash($_GET['branch'] ?? 'main');
    $uid = absint($_GET['user'] ?? 0);
    $base = admin_url('admin.php?page=order-desk');
    ?>
    <div class="wrap" dir="ltr" style="max-width:940px;text-align:left">
    <h1>Order Desk <a class="page-title-action" href="<?php echo esc_url(url()); ?>">Open dashboard</a></h1>
    <h2 class="nav-tab-wrapper">
    <?php foreach ($tabs as $id=>$title): ?>
        <a class="nav-tab <?php echo $tab === $id ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('tab', $id, $base)); ?>"><?php echo esc_html($title); ?></a>
    <?php endforeach; ?>
    </h2>
    <?php if ($notice): ?><div class="notice notice-info"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
    <div class="card" style="max-width:none;padding:24px">
    <?php if (in_array($tab, ['access','branches'], true)): ?>
    <form method="get">
        <input type="hidden" name="page" value="order-desk"><input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
        <?php if ($tab === 'branches'): ?>
        <select name="branch">
            <option value="new" <?php selected($key, 'new'); ?>>Add a standalone branch</option>
            <?php foreach ($list + shipping_instances() as $id=>$title): ?>
            <option value="<?php echo esc_attr($id); ?>" <?php selected($id, $key); ?>><?php echo esc_html($title.' · '.$id); ?></option>
            <?php endforeach; ?>
        </select>
        <?php else: ?>
        <select name="user" required><option value="">Select a user</option>
            <?php foreach (get_users(['fields'=>['ID','display_name','user_login']]) as $user): ?>
            <option value="<?php echo esc_attr($user->ID); ?>" <?php selected($uid, $user->ID); ?>><?php echo esc_html($user->display_name.' · '.$user->user_login); ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <button class="button">Select</button>
    </form><hr>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url(add_query_arg(['tab'=>$tab,'user'=>$uid], $base)); ?>">
    <?php wp_nonce_field('md_admin'); ?>
    <?php if ($tab === 'general'): ?>
        <h2>Appearance and timing</h2>
        <p><label>Dashboard name <input name="name" value="<?php echo esc_attr($settings['name']); ?>"></label>
        <label>Accent color <input type="color" name="accent" value="<?php echo esc_attr($settings['accent']); ?>"></label></p>
        <p><input type="hidden" name="logo" value="<?php echo esc_attr($settings['logo']); ?>">
        <img id="md-logo" width="52" src="<?php echo esc_url(wp_get_attachment_image_url($settings['logo'], 'thumbnail')); ?>" alt="">
        <button type="button" class="button" id="md-select">Choose logo</button> <button type="button" class="button" id="md-remove">Remove</button></p>
        <?php foreach (['interval'=>'Dashboard refresh interval (seconds)','prep'=>'Default preparation time (minutes)','stale'=>'Stale tracking alert Uber (minutes)'] as $id=>$label): ?>
        <p><label><?php echo esc_html($label); ?> <input type="number" min="1" name="<?php echo esc_attr($id); ?>" value="<?php echo esc_attr($settings[$id]); ?>"></label></p>
        <?php endforeach; ?>
        <h2>Printing</h2>
        <p><label><input type="checkbox" name="auto" <?php checked($settings['auto']); ?>> Enable automatic kitchen printing for selected branches</label></p>
        <a href="<?php echo esc_url(add_query_arg('tab','templates',$base)); ?>">Edit print templates and default paper sizes</a>
    <?php elseif ($tab === 'templates'): ?>
        <?php template_editor(); ?>
    <?php elseif ($tab === 'branches'): ?>
        <?php $print = $settings['printing'][$key] ?? []; ?>
        <p>Uber branches are imported from the delivery plugin. For pickup, select a dedicated shipping method for each branch and enter its name.</p>
        <input type="hidden" name="branch" value="<?php echo esc_attr($key); ?>">
        <p><label>Branch name <input required name="name" value="<?php echo esc_attr($list[$key] ?? shipping_instances()[$key] ?? ''); ?>"></label></p>
        <?php paper_fields($print + $settings['paper']); ?>
        <p><label><input name="auto" type="checkbox" <?php checked(!empty($print['auto'])); ?>> Automatic kitchen printing for this branch</label></p>
        <p><label><input name="token" type="checkbox"> Generate a new print key</label> <?php echo empty($print['token']) ? 'No key generated' : 'Key active'; ?></p>
        <p>Enter the branch ID and endpoint in the Windows print agent. The key is shown only once.</p>
        <p dir="ltr"><code><?php echo esc_html($key); ?></code> <code><?php echo esc_html(rest_url('order-desk/v1/print')); ?></code></p>
        <a href="<?php echo esc_url(plugin_dir_url(__FILE__).'printer.ps1'); ?>" download>Download Windows print agent</a>
    <?php elseif ($uid): ?>
        <?php $roles = (array)get_user_meta($uid, 'order_desk_access', true); ?>
        <input type="hidden" name="user" value="<?php echo esc_attr($uid); ?>">
        <p>Administrators have access to all branches. Branch managers can also view reports. Operators can manage order status and printing.</p>
        <table class="widefat striped"><tbody>
        <?php foreach ($list as $id=>$title): ?>
            <tr><td><?php echo esc_html($title); ?></td><td><select name="role[<?php echo esc_attr($id); ?>]">
                <option value="">No access</option>
                <?php foreach (ROLES as $value=>$label): ?>
                    <option value="<?php echo esc_attr($value); ?>" <?php selected($roles[$id] ?? '', $value); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    <?php endif; ?>
    <?php if ($tab !== 'access' || $uid) submit_button('Save changes', 'primary', 'md_save'); ?>
    </form></div>
    <p>Order Desk <?php echo esc_html(VERSION); ?> · <a href="https://unlimitedexposure.com/">Unlimited Exposure</a> · Mohammad Mohseni · <a href="mailto:3sha.org@gmail.com">3sha.org@gmail.com</a></p>
    </div>
    <?php
}
