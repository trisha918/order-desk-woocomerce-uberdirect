jQuery(function ($) {
    $('#md-select').on('click', function () {
        const media = wp.media({library: {type: 'image'}, multiple: false});
        media.on('select', () => {
            const image = media.state().get('selection').first().toJSON();
            $('input[name=logo]').val(image.id);
            $('#md-logo').attr('src', image.url);
        });
        media.open();
    });
    $('#md-remove').on('click', () => {
        $('input[name=logo]').val(0);
        $('#md-logo').removeAttr('src');
    });
});
