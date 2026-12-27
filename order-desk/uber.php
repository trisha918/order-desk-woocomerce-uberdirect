<?php
namespace OrderDesk;
defined('ABSPATH') || exit;

function delivery($order): array {
    $live = (array)$order->get_meta('_md_live');
    unset($live[0]);
    $event = (array)$order->get_meta('_uber_direct_webhook_event');
    $status = $order->get_meta('_uber_direct_status');
    $at = max((int)($event['time'] ?? 0), (int)($live['at'] ?? 0));
    return [
        'id'=>$order->get_meta('_uber_direct_delivery_id'), 'status'=>$status, 'at'=>$at,
        'tracking'=>$order->get_meta('_uber_direct_tracking_url'),
        'dropoff'=>strtotime($order->get_meta('_uber_direct_eta')) ?: 0,
        'active'=>!in_array($status, ['delivered','returned','canceled'], true) && (bool)$order->get_meta('_uber_direct_delivery_id'),
        'canCancel'=>in_array($status, ['pending','pickup'], true) && empty($live['picked']) && (bool)$order->get_meta('_uber_direct_delivery_id'),
        'stale'=>!in_array($status, ['delivered','returned','canceled'], true) && (!$at || time()-$at > config()['stale']*60)
    ] + $live;
}

function queue_refresh(int $id, array $delivery): void {
    if (!$delivery['id'] || !function_exists('as_enqueue_async_action') || !class_exists('\Uber_Direct_API')) return;
    if (in_array($delivery['status'], ['delivered','returned','canceled'], true)) return;
    if (time() - ($delivery['checked'] ?? 0) < max(30, config()['interval'])) return;
    if (!get_transient('md_refresh_'.$id)) {
        set_transient('md_refresh_'.$id, 1, 60);
        as_enqueue_async_action('order_desk_refresh', [$id], 'order_desk', true);
    }
}

add_action('order_desk_refresh', function ($id) {
    locked($id, function ($order) {
        $data = delivery($order);
        if (time() - ($data['checked'] ?? 0) >= 30 && !in_array($data['status'], ['delivered','returned','canceled'], true)) {
            refresh_delivery($order);
        }
    });
});

function refresh_delivery($order): void {
    request_delivery($order, false);
}

function cancel_delivery($order): void {
    if (!delivery($order)['canCancel']) throw new \RuntimeException('This delivery is no longer eligible for cancellation.');
    refresh_delivery($order);
    if (!delivery($order)['canCancel']) throw new \RuntimeException('Uber updated the delivery. Cancellation is no longer available.');
    request_delivery($order, true);
    record($order, 'Canceled Uber delivery');
}

function request_delivery($order, bool $cancel): void {
    $id = $order->get_meta('_uber_direct_delivery_id');
    $org = $order->get_meta('_uber_selected_org_id');
    if (!$id || !$org || !class_exists('\Uber_Direct_API') || !defined('Uber_Direct_API_URL_DELIVERIES')) {
        throw new \RuntimeException('The delivery ID or Uber Direct connection is unavailable.');
    }
    $token = \Uber_Direct_API::get_access_token();
    if (!$token) throw new \RuntimeException('Connection to Uber Direct failed.');
    $endpoint = sprintf(Uber_Direct_API_URL_DELIVERIES, rawurlencode($org)).'/'.rawurlencode($id);
    $args = [
        'headers'=>['Authorization'=>'Bearer '.$token], 'timeout'=>8, 'redirection'=>0
    ];
    $response = $cancel ? wp_remote_post($endpoint.'/cancel', $args) : wp_remote_get($endpoint, $args);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if ($cancel && (($data['status'] ?? '') !== 'canceled' || ($data['id'] ?? '') !== $id || wp_remote_retrieve_response_code($response) !== 200)) {
        throw new \RuntimeException('Uber did not confirm cancellation. Refresh the delivery before trying again.');
    }
    if (wp_remote_retrieve_response_code($response) !== 200 || ($data['id'] ?? '') !== $id || empty($data['status'])) {
        throw new \RuntimeException('Uber returned no new status. Previous data retained.');
    }
    save_delivery($order, $data, time(), true);
}

function save_delivery($order, array $data, int $at, bool $polled): void {
    $live = (array)$order->get_meta('_md_live');
    unset($live[0]);
    $previous = $order->get_meta('_uber_direct_status');
    $status = sanitize_key($data['status']);
    if (in_array($previous, ['delivered','returned'], true) && $status !== $previous) return;
    if ($previous === 'canceled' && !in_array($status, ['canceled','returned'], true)) return;
    if (!$polled && ($live['at'] ?? 0) > $at) return;
    $live['at'] = $at;
    if (isset($data['live_mode'])) $live['sandbox'] = $data['live_mode'] === false;
    if ($polled) $live['checked'] = $at;
    foreach (['pickup_eta'=>'pickup','dropoff_eta'=>'dropoff','pickup_dt'=>'picked','dropoff_dt'=>'delivered'] as $field=>$key) {
        if (!empty($data[$field]) && ($time = strtotime($data[$field]))) $live[$key] = $time;
    }
    if ($status === 'delivered') $live['delivered'] ??= $at;
    if (in_array($status, ['pickup_complete','dropoff'], true)) $live['picked'] ??= $at;
    if ($status === 'pickup' && !empty($data['courier_imminent'])) $live['arrival'] ??= $at;
    $courier = $data['courier'] ?? [];
    if (!empty($courier['public_phone_info']['phone_number'])) {
        $courier['phone_number'] = $courier['public_phone_info']['phone_number'];
        $live['courier']['pin'] = sanitize_text_field($courier['public_phone_info']['pin_code'] ?? '');
    }
    foreach (['name','phone_number','vehicle_type','vehicle_make','vehicle_model','license_plate'] as $field) {
        if (isset($courier[$field])) $live['courier'][$field] = sanitize_text_field($courier[$field]);
    }
    if (isset($courier['location']['lat'], $courier['location']['lng'])) {
        $live['position'] = [(float)$courier['location']['lat'], (float)$courier['location']['lng']];
    }
    $proof = $data['dropoff']['verification'] ?? [];
    foreach (['picture','signature'] as $type) {
        if (isset($proof[$type]['image_url'])) $live['proof'][$type] = esc_url_raw($proof[$type]['image_url'], ['https']);
    }
    if (!empty($data['tracking_url'])) $order->update_meta_data('_uber_direct_tracking_url', esc_url_raw($data['tracking_url'], ['https']));
    if (!empty($data['dropoff_eta'])) $order->update_meta_data('_uber_direct_eta', sanitize_text_field($data['dropoff_eta']));
    $order->update_meta_data('_uber_direct_status', $status);
    $order->update_meta_data('_md_live', $live);
    if (($live['logged'] ?? '') !== $status) {
        $live['logged'] = $status;
        $order->update_meta_data('_md_live', $live);
        record($order, 'Delivery status · '.$status, 'Uber Direct');
    } else {
        $order->save_meta_data();
    }
}

add_filter('rest_request_after_callbacks', function ($response, $handler, $request) {
    if ($request->get_route() !== '/uber-direct/v1/webhook' || is_wp_error($response) || $response->get_status() !== 200) return $response;
    $body = $request->get_json_params();
    $id = \Uber_Helper::uber_direct_get_order_id_by_workflow_uuid($body['data']['uuid'] ?? '', $body['delivery_id'] ?? '');
    if (!$id) return $response;
    try {
        locked($id, function ($order) use ($body) {
            $event = $order->get_meta('_uber_direct_webhook_event');
            if (($event['id'] ?? '') !== $body['id']) return;
            save_delivery($order, ['status'=>$body['status']] + $body['data'], (int)$event['time'], false);
        });
    } catch (\Throwable $error) {
        return new \WP_Error('md_busy', 'Please retry', ['status'=>503]);
    }
    return $response;
}, 10, 3);
