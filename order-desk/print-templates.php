<?php
namespace OrderDesk;
defined('ABSPATH') || exit;

function print_sections(string $type): array {
    $shared = ['branch'=>'Branch name', 'placed'=>'Order date and time', 'method'=>'Shipping method', 'target'=>'Scheduled time'];
    return match ($type) {
        'kitchen'=>$shared + ['ready'=>'Ready by', 'options'=>'Item modifiers', 'note'=>'Order notes'],
        'customer'=>$shared + ['customer'=>'Customer name', 'options'=>'Item modifiers', 'payment'=>'Payment details', 'note'=>'Order notes'],
        'label'=>$shared + ['phone'=>'Recipient phone', 'delivery'=>'Uber delivery ID', 'barcode'=>'Order barcode', 'note'=>'Delivery notes']
    };
}

function print_defaults(string $type): array {
    $sections = array_keys(print_sections($type));
    if ($type === 'label') $sections = array_diff($sections, ['placed','note']);
    return [
        'title'=>['customer'=>'Sales receipt','kitchen'=>'Kitchen ticket','label'=>'Delivery label'][$type],
        'header'=>'', 'footer'=>'',
        'logo'=>$type === 'customer', 'size'=>$type === 'customer' ? 10 : 12,
        'margin'=>3, 'spacing'=>'standard', 'sections'=>array_values($sections)
    ];
}

function print_template(string $type): array {
    $settings = config();
    $defaults = print_defaults($type);
    if ($type === 'customer') $defaults['footer'] = $settings['footer'];
    return ($settings['templates'][$type] ?? []) + $defaults;
}

function sanitize_template(string $type, array $data): array {
    $defaults = print_defaults($type);
    $sections = array_intersect(array_keys(print_sections($type)), (array)($data['sections'] ?? []));
    return [
        'title'=>sanitize_text_field($data['title'] ?? '') ?: $defaults['title'],
        'header'=>sanitize_textarea_field($data['header'] ?? ''),
        'footer'=>sanitize_textarea_field($data['footer'] ?? ''),
        'logo'=>$type !== 'kitchen' && isset($data['logo']),
        'size'=>max(8, min(16, absint($data['size'] ?? $defaults['size']))),
        'margin'=>max(2, min(8, absint($data['margin'] ?? 3))),
        'spacing'=>in_array($data['spacing'] ?? '', ['compact','standard','roomy'], true) ? $data['spacing'] : 'standard',
        'sections'=>array_values($sections)
    ];
}

function print_sample(): array {
    return [
        'number'=>'10458', 'branch'=>'Downtown', 'method'=>'Uber Direct', 'placed'=>'2026/12/26 17:20',
        'target'=>'2026/12/26 18:00', 'ready'=>'17:45', 'name'=>'Alex Morgan', 'recipient'=>'Alex Morgan',
        'phone'=>'+1 416 555 0110', 'address'=>'100 Queen Street West, Suite 12, Toronto, ON M5H 2N2',
        'delivery'=>'del_sample_10458', 'count'=>3, 'note'=>'Leave at reception. Ring the bell.',
        'items'=>[
            ['qty'=>2, 'name'=>'Tiramisu', 'price'=>'$40.00', 'options'=>['Extra cocoa','No nuts']],
            ['qty'=>1, 'name'=>'Espresso', 'price'=>'$4.00', 'options'=>['Oat milk']]
        ],
        'totals'=>[['Subtotal','$44.00'],['Delivery','$5.00'],['Tax','$6.37'],['Total','$55.37']],
        'payment'=>'Credit card', 'paid'=>true, 'copy'=>1
    ];
}

function template_editor(): void {
    $settings = config();
    $types = array_keys(PRINTS);
    $type = sanitize_key($_POST['template_type'] ?? $_GET['template_type'] ?? 'customer');
    if (!isset(PRINTS[$type])) $type = 'customer';
    $template = print_template($type);
    $preview = [
        'type'=>$type, 'paper'=>$settings['paper'][$type], 'row'=>print_sample(), 'template'=>$template,
        'logo'=>wp_get_attachment_image_url($settings['logo'], 'thumbnail'), 'name'=>$settings['name'],
        'defaults'=>print_defaults($type)
    ];
    ?>
    <div id="od-editor" data-preview="<?php echo esc_attr(wp_json_encode($preview)); ?>">
        <div class="od-tabs">
        <?php foreach ($types as $key): ?>
            <a class="button <?php echo $key === $type ? 'button-primary' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=order-desk&tab=templates&template_type='.$key)); ?>"><?php echo esc_html(PRINTS[$key]); ?></a>
        <?php endforeach; ?>
        </div>
        <input type="hidden" name="template_type" value="<?php echo esc_attr($type); ?>">
        <div class="od-columns">
            <section class="od-controls">
                <h2>Layout</h2>
                <label>Title <input name="title" maxlength="60" required value="<?php echo esc_attr($template['title']); ?>"></label>
                <label>Header text <textarea name="header" rows="2" maxlength="250"><?php echo esc_textarea($template['header']); ?></textarea></label>
                <label>Footer text <textarea name="footer" rows="2" maxlength="250"><?php echo esc_textarea($template['footer']); ?></textarea></label>
                <?php if ($type !== 'kitchen'): ?>
                    <label class="od-check"><input type="checkbox" name="logo" <?php checked($template['logo']); ?>> Show store logo</label>
                <?php endif; ?>
                <div class="od-grid">
                    <label>Font size (pt) <input name="size" type="number" min="8" max="16" value="<?php echo esc_attr($template['size']); ?>"></label>
                    <label>Margin (mm) <input name="margin" type="number" min="2" max="8" value="<?php echo esc_attr($template['margin']); ?>"></label>
                    <label>Spacing <select name="spacing">
                        <?php foreach (['compact','standard','roomy'] as $spacing): ?>
                            <option value="<?php echo esc_attr($spacing); ?>" <?php selected($spacing, $template['spacing']); ?>><?php echo esc_html(ucfirst($spacing)); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Default paper <select name="paper">
                        <?php foreach (['58','80','100','A4'] as $size): ?>
                            <option value="<?php echo esc_attr($size); ?>" <?php selected($size, $settings['paper'][$type]); ?>><?php echo esc_html($size === 'A4' ? $size : $size.' mm'); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <h2>Visible sections</h2>
                <div class="od-grid">
                <?php foreach (print_sections($type) as $key=>$name): ?>
                    <label class="od-check"><input type="checkbox" name="sections[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key,$template['sections'],true)); ?>> <?php echo esc_html($name); ?></label>
                <?php endforeach; ?>
                </div>
                <p class="description">Branch paper settings and personal print preferences can override the default size.</p>
                <button type="button" class="button" id="od-reset">Restore defaults</button>
            </section>
            <section class="od-preview">
                <div class="od-preview-title"><strong>Sample order</strong><button type="button" id="od-test" class="button">Print sample</button></div>
                <div id="od-paper"></div>
            </section>
        </div>
    </div>
    <?php
}
