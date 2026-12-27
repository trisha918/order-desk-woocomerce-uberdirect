<?php
namespace OrderDesk;
defined('ABSPATH') || exit;

function filters(array $params): array {
    $out = [];
    foreach (['q','branch','method','status','stage','from','to','attention','scope'] as $key) {
        $out[$key] = sanitize_text_field($params[$key] ?? '');
    }
    return $out;
}

function device_zone(array $params): \DateTimeZone {
    $name = $params['zone'] ?? '';
    if (!is_string($name) || !in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
        return wp_timezone();
    }
    return new \DateTimeZone($name);
}

function normalized(string $value): string {
    return strtolower(remove_accents($value));
}

function matches($order, string $query): bool {
    $query = trim(normalized($query), ' #');
    if (!$query) return true;
    $fields = [
        $order->get_id(), $order->get_order_number(), $order->get_formatted_billing_full_name(),
        $order->get_formatted_shipping_full_name(), $order->get_billing_email(), $order->get_billing_company(),
        $order->get_billing_phone(), $order->get_shipping_phone(), $order->get_billing_address_1(),
        $order->get_shipping_address_1(), $order->get_billing_postcode(), $order->get_shipping_postcode(),
        $order->get_meta('_uber_direct_delivery_id'), $order->get_meta('_uber_direct_workflow_uuid')
    ];
    if (str_contains(normalized(implode(' ', $fields)), $query)) return true;
    if (!preg_match('/^[\d\s()+.-]+$/', $query)) return false;
    $digits = preg_replace('/\D/', '', $query);
    foreach ([$order->get_billing_phone(), $order->get_shipping_phone()] as $phone) {
        if ($digits && str_contains(preg_replace('/\D/', '', $phone), $digits)) return true;
    }
    return false;
}

function summary($order, string $role): array {
    $settings = config();
    $type = $order->get_meta('_uber_direct_delivery_type');
    $method = $order->get_shipping_method() ?: 'No shipping';
    $kind = 'other';
    foreach ($order->get_shipping_methods() as $shipping) {
        if (in_array($shipping->get_method_id(), ['local_pickup','pickup_location'], true)) $kind = 'pickup';
        if ($shipping->get_method_id() === 'uber_direct') $kind = 'uber';
    }
    if ($type === 'pickup') $kind = 'pickup';
    if (in_array($type, ['asap','scheduled','uber'], true) || $order->get_meta('_uber_direct_delivery_id')) $kind = 'uber';
    $slot = $kind === 'pickup' ? 'pickup_' : '_uber_scheduled_';
    $date = $order->get_meta($slot.'date');
    $time = $order->get_meta($slot.'time');
    $scheduled = $date && $time ? date_create_immutable_from_format('!Y-m-d H:i', "$date $time", wp_timezone()) : false;
    $created = $order->get_date_created()?->getTimestamp() ?? time();
    $target = $scheduled ? $scheduled->getTimestamp() : 0;
    $ready = (int)$order->get_meta('_md_ready') ?: ($target ? $target - ($kind === 'uber' ? 1800 : 0) : $created + $settings['prep']*60);
    $status = $order->get_status();
    $stage = $order->get_meta('_md_stage') ?: 'new';
    $delivery = $kind === 'uber' ? delivery($order) : [];
    $draft = $status === 'checkout-draft';
    $closed = in_array($status, ['cancelled','failed','refunded'], true);
    if ($closed || $status === 'completed' || in_array($delivery['status'] ?? '', ['pickup_complete','dropoff','delivered'], true)) $stage = 'done';
    $warning = '';
    if (!$draft && !$closed && $stage !== 'done' && time() > $ready) $warning = 'Preparation overdue';
    if (!$draft && !$closed && $kind === 'uber') {
        if ($stage === 'ready' && in_array($delivery['status'], ['', 'pending'], true)) $warning = 'Ready, waiting for a driver';
        if ($delivery['stale'] && $delivery['id']) $warning = 'Tracking needs an update';
        if ($target && time() > $target && $delivery['status'] !== 'delivered') $warning = 'Delivery overdue';
        if (in_array($delivery['status'], ['canceled','returned'], true)) $warning = 'Delivery canceled or returned';
    }
    if ($order->get_meta('_md_job') === 'failed' && !$closed && !$draft) $warning = 'Kitchen print failed';
    $row = [
        'id'=>$order->get_id(), 'number'=>$order->get_order_number(), 'branch'=>branch($order), 'role'=>$role,
        'created'=>$created, 'status'=>$status, 'stage'=>$stage, 'closed'=>$closed, 'draft'=>$draft, 'kind'=>$kind, 'method'=>$method,
        'target'=>$target, 'ready'=>$ready, 'start'=>$ready - $settings['prep']*60, 'warning'=>$warning,
        'count'=>$order->get_item_count(), 'delivery'=>$delivery, 'version'=>version($order)
    ];
    if ($role === 'kitchen') {
        $row['delivery'] = array_intersect_key($delivery, array_flip(['status','pickup','dropoff','stale','at']));
    } else {
        $row['name'] = $order->get_formatted_billing_full_name();
        $row['total'] = html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8');
    }
    return $row;
}

function version($order): string {
    return hash('sha256', wp_json_encode([
        $order->get_status(), $order->get_date_modified()?->getTimestamp(), branch($order),
        $order->get_meta('_md_revision'), $order->get_meta('_uber_direct_status')
    ]));
}

function listing(array $params): array {
    $filter = filters($params);
    $roles = access();
    $report = $params['op'] === 'report';
    $page = max(1, absint($params['page'] ?? 1));
    $limit = 32;
    $rows = $stats = [];
    $alerts = 0;
    $counts = array_fill_keys(array_keys(STAGES), 0);
    $args = ['limit'=>100, 'paged'=>1, 'type'=>'shop_order', 'orderby'=>'date','order'=>'DESC'];
    $from = $filter['from'];
    $to = $filter['to'];
    $zone = device_zone($params);
    if ($filter['status'] && isset(wc_get_order_statuses()[$filter['status']])) $args['status'] = $filter['status'];
    $scope = $filter['scope'] ?: 'today';
    if (!$filter['attention'] && ($filter['q'] || $from || $to || $filter['status'])) $scope = 'history';
    if (!$report && !$filter['q'] && !$from && !$to && !$filter['attention'] && $scope === 'today') {
        $from = $to = wp_date('Y-m-d', null, $zone);
    }
    foreach ([$from,$to] as $date) {
        if ($date && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !checkdate((int)substr($date,5,2), (int)substr($date,8,2), (int)substr($date,0,4)))) {
            throw new \RuntimeException('Invalid date.');
        }
    }
    $start = $from ? (new \DateTimeImmutable($from, $zone))->getTimestamp() : null;
    $end = $to ? (new \DateTimeImmutable($to, $zone))->modify('+1 day')->getTimestamp() - 1 : null;
    if ($from && $to) $args['date_created'] = "$start...$end";
    elseif ($from) $args['date_created'] = ">=$start";
    elseif ($to) $args['date_created'] = "<=$end";
    if (!$filter['status']) {
        $exclude = ['wc-checkout-draft'];
        if ($scope === 'open' || $filter['attention']) {
            $exclude = array_merge($exclude, ['wc-completed','wc-cancelled','wc-failed','wc-refunded']);
        }
        $args['status'] = array_values(array_diff(array_keys(wc_get_order_statuses()), $exclude));
    }
    $queries = [$args];
    if ($scope === 'open' && !$filter['status'] && !$report) {
        $active = ['status'=>['wc-completed','wc-cancelled','wc-failed','wc-refunded']] + $args;
        $active['md_active_delivery'] = true;
        if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $active['meta_query'] = active_delivery_query();
        }
        $queries[] = $active;
    }
    $total = 0;
    $methods = [];
    foreach ($queries as $args) {
        do {
            $orders = wc_get_orders($args);
            foreach ($orders as $order) {
                $key = branch($order);
                $role = $roles[$key] ?? (current_user_can('manage_options') ? 'admin' : '');
                if (!$role || ($filter['branch'] && $key !== $filter['branch'])) continue;
                if ($order->has_status('checkout-draft') && ($report || $role === 'kitchen')) continue;
                if ($report) {
                    if (in_array($role, ['admin','manager'], true)) report_row($stats, $order, $key);
                    continue;
                }
                if ($filter['q'] && ($role === 'kitchen'
                    ? !str_contains(normalized($order->get_order_number()), trim(normalized($filter['q']), ' #'))
                    : !matches($order, $filter['q']))) continue;
                $row = summary($order, $role);
                $methods[$row['method']] = $row['method'];
                if ($filter['method'] && !in_array($filter['method'], [$row['kind'], $row['method']], true)) continue;
                if ($scope === 'open' && empty($row['delivery']['active']) && ($row['closed'] || $row['draft'] || ($row['stage'] === 'done' && !$row['warning']))) continue;
                $counts[$row['stage']]++;
                if ($row['warning']) $alerts++;
                if ($filter['stage'] && $row['stage'] !== $filter['stage']) continue;
                if ($filter['attention'] && !$row['warning']) continue;
                $total++;
                if ($total > ($page-1)*$limit && count($rows) < $limit) $rows[] = $row;
            }
            $args['paged']++;
        } while (count($orders) === $args['limit']);
    }
    if ($report) return $stats;
    foreach ($rows as $row) {
        if ($row['kind'] === 'uber' && !$row['draft']) queue_refresh($row['id'], $row['delivery']);
    }
    return compact('rows','counts','total','methods','alerts');
}

function active_delivery_query(): array {
    return [
        ['key'=>'_uber_direct_delivery_id','compare'=>'EXISTS'],
        ['relation'=>'OR',
            ['key'=>'_uber_direct_status','compare'=>'NOT EXISTS'],
            ['key'=>'_uber_direct_status','compare'=>'NOT IN','value'=>['delivered','returned','canceled']]
        ]
    ];
}

add_filter('woocommerce_order_data_store_cpt_get_orders_query', function ($query, $args) {
    if (!empty($args['md_active_delivery'])) $query['meta_query'][] = active_delivery_query();
    return $query;
}, 10, 2);

function report_row(array &$stats, $order, string $key): void {
    $s = summary($order, 'manager');
    $times = (array)$order->get_meta('_md_times');
    $d = $s['delivery'];
    $stats[$key] ??= ['orders'=>0,'prep'=>[],'wait'=>[],'delay'=>[]];
    $stats[$key]['orders']++;
    if (isset($times['ready'], $times['prep']) && $times['ready'] >= $times['prep']) {
        $stats[$key]['prep'][] = $times['ready'] - $times['prep'];
    }
    if (!empty($d['arrival']) && !empty($d['picked']) && $d['picked'] >= $d['arrival']) {
        $stats[$key]['wait'][] = $d['picked'] - $d['arrival'];
    }
    if ($s['target'] && !empty($d['delivered'])) $stats[$key]['delay'][] = max(0, $d['delivered'] - $s['target']);
}

function detail($order, bool $kitchenTicket = false): array {
    $role = $kitchenTicket ? 'kitchen' : ($order instanceof \WC_Order ? role($order) : '');
    if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order' || !$role || ($role === 'kitchen' && $order->has_status('checkout-draft'))) {
        throw new \RuntimeException('Order unavailable.');
    }
    $row = summary($order, $role);
    $row['note'] = $order->get_customer_note();
    $row['items'] = [];
    foreach ($order->get_items() as $item) {
        $options = [];
        foreach ($item->get_formatted_meta_data() as $meta) {
            $options[] = wp_strip_all_tags($meta->display_key.': '.$meta->display_value);
        }
        $line = ['name'=>$item->get_name(), 'qty'=>$item->get_quantity(), 'options'=>$options];
        if ($role !== 'kitchen') $line['price'] = html_entity_decode(wp_strip_all_tags($order->get_formatted_line_subtotal($item)));
        $row['items'][] = $line;
    }
    if ($role !== 'kitchen') {
        $row['address'] = wp_strip_all_tags(str_replace('<br/>', ', ', $order->get_formatted_shipping_address() ?: $order->get_formatted_billing_address()));
        if ($order->get_meta('_md_test_destination') && $row['kind'] === 'uber') {
            $row['delivery']['destination'] = $order->get_meta('_md_test_destination');
        }
        $row['email'] = $order->get_billing_email();
        $row['phone'] = $order->get_billing_phone();
        $row['recipient'] = $order->get_formatted_shipping_full_name() ?: $row['name'];
        $row['recipientPhone'] = $order->get_shipping_phone() ?: $row['phone'];
        $row['payment'] = $order->get_payment_method_title();
        $row['totals'] = [];
        $row['totalRows'] = [];
        foreach ($order->get_order_item_totals() as $line) {
            $row['totals'][] = html_entity_decode(wp_strip_all_tags($line['label'].' '.$line['value']), ENT_QUOTES, 'UTF-8');
            $row['totalRows'][] = [
                rtrim(wp_strip_all_tags($line['label']), ': '),
                html_entity_decode(wp_strip_all_tags($line['value']), ENT_QUOTES, 'UTF-8')
            ];
        }
        $row['paid'] = $order->is_paid();
        $row['history'] = [];
        foreach (array_reverse((array)$order->get_meta('_md_history')) as $event) {
            if (is_array($event) && isset($event['text'], $event['by']) && is_numeric($event['at'] ?? null)) {
                $row['history'][] = $event;
            }
        }
        $row['job'] = $order->get_meta('_md_job');
    }
    return $row;
}

function change(array $params): array {
    return locked(absint($params['id']), function ($order) use ($params) {
        $role = role($order);
        if (!$role || $role === 'view' || $order->has_status('checkout-draft')) throw new \RuntimeException('Permission denied.');
        if ($params['op'] === 'track' && $role !== 'kitchen') {
            $delivery = delivery($order);
            if ($delivery['active'] && time() - ($delivery['checked'] ?? 0) >= 30) refresh_delivery($order);
            return detail($order);
        }
        if ($params['op'] === 'refresh' && $role !== 'kitchen') {
            refresh_delivery($order);
            return detail($order);
        }
        if ($params['op'] === 'print') return print_order($order, $params['type'], $role, false, device_zone($params));
        if (($params['version'] ?? '') !== version($order)) {
            throw new \RuntimeException('The order has changed. Review the latest information.');
        }
        if ($params['op'] === 'cancelDelivery') {
            if ($role === 'kitchen') throw new \RuntimeException('Permission denied.');
            cancel_delivery($order);
            return detail($order);
        }
        $value = sanitize_text_field($params['value']);
        $row = summary($order, $role);
        switch ($params['field']) {
            case 'stage':
                if (!isset(STAGES[$value]) || $row['closed'] || $row['stage'] === 'done' || ($role === 'kitchen' && !in_array($value, ['prep','ready'], true))) break;
                $times = (array)$order->get_meta('_md_times');
                $times[$value] = time();
                $order->update_meta_data('_md_times', $times);
                $order->update_meta_data('_md_stage', $value);
                $message = STAGES[$row['stage']].' → '.STAGES[$value];
                break;
            case 'ready':
                $time = date_create_immutable_from_format('!Y-m-d\TH:i', $value, device_zone($params));
                if (!$time || $time->format('Y-m-d\TH:i') !== $value) break;
                $order->update_meta_data('_md_ready', $time->getTimestamp());
                $message = 'Preparation time '.$value;
                break;
            case 'status':
                if ($role === 'kitchen' || $value === 'wc-checkout-draft' || !isset(wc_get_order_statuses()[$value])) break;
                if ($value === 'wc-cancelled' && ($row['status'] === 'completed' || ($row['delivery']['status'] ?? '') === 'delivered')) {
                    throw new \RuntimeException('This order has already been fulfilled.');
                }
                $message = (statuses()['wc-'.$order->get_status()] ?? $order->get_status()).' → '.statuses()[$value];
                $order->set_status($value);
                break;
            case 'branch':
                $reason = sanitize_text_field($params['reason'] ?? '');
                if ($role !== 'admin' || !$reason || !isset(branches()[$value])) break;
                $message = (branches()[$row['branch']] ?? $row['branch']).' → '.branches()[$value].' / '.$reason;
                if ($order->get_meta('_md_job') === 'claimed') throw new \RuntimeException('Printing is in progress. Retry after the job finishes.');
                $order->update_meta_data('_md_branch', $value);
                break;
        }
        if (!isset($message)) throw new \RuntimeException('Invalid change or missing information.');
        $order->update_meta_data('_md_revision', wp_generate_uuid4());
        $order->save();
        record($order, $message);
        return detail($order);
    });
}
