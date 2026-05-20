/* global wp */
jQuery(function ($) {
    var SELECTORS = {
        ID:      '#pure-og-id',
        URL:     '#pure-og-url',
        PREVIEW: '#pure-og-preview',
        PICK:    '#pure-og-pick',
        CLEAR:   '#pure-og-clear',
    };

    var MEDIA_CONFIG = {
        title:    'Select Default OG Image',
        button:   {text: 'Use this image'},
        multiple: false,
        library:  {type: 'image'},
    };

    var frame;

    $(SELECTORS.PICK).on('click', function () {
        if (frame) {
            frame.open();
            return;
        }

        frame = wp.media(MEDIA_CONFIG);

        frame.on('select', function () {
            var att = frame.state().get('selection').first().toJSON();
            $(SELECTORS.ID).val(att.id);
            $(SELECTORS.URL).val(att.url);
            $(SELECTORS.PREVIEW)
                .html('<img src="' + att.url + '" style="max-width:120px;height:auto;display:block;margin-bottom:8px">')
                .show();
            $(SELECTORS.CLEAR).show();
        });

        frame.open();
    });

    $(SELECTORS.CLEAR).on('click', function () {
        $(SELECTORS.ID).val(0);
        $(SELECTORS.URL).val('');
        $(SELECTORS.PREVIEW).empty().hide();
        $(this).hide();
    });
});
