<?php
namespace OrderDesk;
defined('ABSPATH') || exit;

function print_order($order, string $type, string $role, bool $auto = false, ?\DateTimeZone $zone = null): array {
    if (!isset(PRINTS[$type]) || ($role === 'kitchen' && $type !== 'kitchen') || ($auto && $type !== 'kitchen')) {
        throw new \RuntimeException('Printing denied.');
    }
    $row = detail($order, $auto);
    $settings = config();
    $store = $settings['printing'][$row['branch']] ?? [];
    $paper = (!$auto ? preferences()['paper'] : '') ?: ($store[$type] ?? '') ?: $settings['paper'][$type];
    $counts = (array)$order->get_meta('_md_prints');
    $copy = ($counts[$type] ?? 0) + 1;
    $template = print_template($type);
    $fields = $template['sections'];
    $enabled = fn($key) => in_array($key, $fields, true);
    $data = [
        'number'=>$row['number'], 'copy'=>$copy, 'count'=>$row['count'],
        'branch'=>$enabled('branch') ? (branches()[$row['branch']] ?? $row['branch']) : '',
        'placed'=>$enabled('placed') ? wp_date('Y/m/d H:i', $row['created'], $zone) : '',
        'method'=>$enabled('method') ? $row['method'] : '',
        'target'=>$enabled('target') && $row['target'] ? wp_date('Y/m/d H:i', $row['target'], $zone) : '',
        'note'=>$enabled('note') ? $row['note'] : ''
    ];
    if ($type === 'label') {
        $data['recipient'] = $row['recipient'];
        $data['address'] = $row['delivery']['destination'] ?? $row['address'];
        $data['phone'] = $enabled('phone') ? $row['recipientPhone'] : '';
        $data['delivery'] = $enabled('delivery') ? ($row['delivery']['id'] ?? '') : '';
    } else {
        $data['items'] = $row['items'];
        if ($type === 'kitchen') {
            foreach ($data['items'] as &$item) unset($item['price']);
            unset($item);
        }
        if (!$enabled('options')) {
            foreach ($data['items'] as &$item) $item['options'] = [];
            unset($item);
        }
        if ($type === 'kitchen') {
            $data['ready'] = $enabled('ready') ? wp_date('H:i', $row['ready'], $zone) : '';
        } else {
            $data['name'] = $enabled('customer') ? $row['name'] : '';
            $data['totals'] = $row['totalRows'];
            $data['payment'] = $enabled('payment') ? $row['payment'] : '';
            $data['paid'] = $row['paid'];
        }
    }
    $counts[$type] = $copy;
    $order->update_meta_data('_md_prints', $counts);
    record($order, 'Print requested '.PRINTS[$type].' · '.$copy, $auto ? 'Automatic printing' : '');
    $result = ['paper'=>$paper, 'type'=>$type, 'template'=>$template, 'name'=>$settings['name']];
    if ($auto) {
        return $result + ['lines'=>kitchen_lines($data, $template, $settings['name'])];
    }
    return $result + ['row'=>$data, 'logo'=>$template['logo'] ? wp_get_attachment_image_url($settings['logo'], 'thumbnail') : ''];
}

function kitchen_lines(array $data, array $template, string $name): array {
    $lines = [$name, $data['branch'], $template['title'].'  #'.$data['number'], $template['header']];
    if ($data['copy'] > 1) $lines[] = 'REPRINT · '.$data['copy'];
    $lines[] = trim($data['placed'].'   '.$data['method']);
    if ($data['target']) $lines[] = 'Scheduled '.$data['target'];
    if ($data['ready']) $lines[] = 'READY BY '.$data['ready'];
    $lines[] = str_repeat('-', 20);
    foreach ($data['items'] as $item) {
        $lines[] = $item['qty'].' x '.$item['name'];
        foreach ($item['options'] as $option) $lines[] = '  • '.$option;
    }
    if ($data['note']) $lines[] = 'NOTE · '.$data['note'];
    $lines[] = str_repeat('-', 20);
    $lines[] = $template['footer'];
    return array_values(array_filter($lines, 'strlen'));
}

function auto_enabled(string $key): bool {
    $settings = config();
    return $settings['auto'] && !empty($settings['printing'][$key]['auto']) && !empty($settings['printing'][$key]['token']);
}

add_action('woocommerce_order_status_changed', function ($id, $from, $to, $order) {
    if (!in_array($to, ['processing','on-hold'], true) || !auto_enabled(branch($order))) return;
    if ($order->get_meta('_md_job')) return;
    $order->update_meta_data('_md_job', 'pending');
    $order->save_meta_data();
}, 20, 4);

add_action('rest_api_init', function () {
    register_rest_route('order-desk/v1', '/print', [
        'methods'=>'POST',
        'permission_callback'=>function ($request) {
            $token = $request->get_header('x-order-desk-key');
            $branch = $request->get_param('branch');
            return $token && is_string($branch) && auto_enabled($branch) && hash_equals(config()['printing'][$branch]['token'], hash('sha256', $token));
        },
        'callback'=>__NAMESPACE__.'\printer'
    ]);
});

function printer($request) {
    $key = $request->get_param('branch');
    try {
        if ($request->get_param('id')) {
            return locked(absint($request->get_param('id')), function ($order) use ($request, $key) {
                $state = $request->get_param('state');
                if (branch($order) !== $key || !in_array($state, ['printed','failed'], true)
                    || $order->get_meta('_md_job') !== 'claimed' || !hash_equals($order->get_meta('_md_claim'), $request->get_param('claim') ?? '')) {
                    throw new \RuntimeException('Invalid print job');
                }
                $order->update_meta_data('_md_job', $state);
                record($order, $state === 'printed' ? 'Sent to printer' : 'Print failed, check manually', 'Automatic printing');
                return ['ok'=>true];
            });
        }
        $args = ['limit'=>50,'paged'=>1,'return'=>'ids','orderby'=>'date','order'=>'ASC','status'=>['processing','on-hold']];
        if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $args['meta_query'] = [['key'=>'_md_job','value'=>'pending']];
        } else {
            $args['md_jobs'] = true;
        }
        do {
            $ids = wc_get_orders($args);
            foreach ($ids as $id) {
                $order = wc_get_order($id);
                if (!$order || branch($order) !== $key) continue;
                $job = locked($id, function ($order) use ($key) {
                    if ($order->get_meta('_md_job') !== 'pending' || branch($order) !== $key || !$order->has_status(['processing','on-hold'])) return null;
                    $claim = wp_generate_uuid4();
                    $order->update_meta_data('_md_claim', $claim);
                    $order->update_meta_data('_md_job', 'claimed');
                    return ['id'=>$order->get_id(), 'claim'=>$claim] + print_order($order, 'kitchen', 'kitchen', true);
                });
                if ($job) return $job;
            }
            $args['paged']++;
        } while (count($ids) === 50);
        return ['id'=>0];
    } catch (\Throwable $error) {
        return new \WP_Error('md_print', 'Print job unavailable', ['status'=>409]);
    }
}

add_filter('woocommerce_order_data_store_cpt_get_orders_query', function ($query, $args) {
    if (!empty($args['md_jobs'])) $query['meta_query'][] = ['key'=>'_md_job','value'=>'pending'];
    return $query;
}, 10, 2);
