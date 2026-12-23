/*
 * Editorial sheet form (controllers/stories): a "Metti in evidenza" button under every image
 * of the sheet (cover, image blocks, galleries, image beside text). It copies the image into
 * the "Immagine in evidenza" field of the sidebar, which is saved with the sheet.
 *
 * Blocks added later come in with an AJAX update, which triggers "render" again.
 */
+function ($) { "use strict";

    var FINDER = '[data-control="mediafinder"].is-image',
        FEATURED = '[data-field-name="featured_image"] ' + FINDER

    function featured() {
        return $(FEATURED).first()
    }

    function valueOf($finder) {
        return $finder.find('[data-find-value]').first().val() || ''
    }

    // The image already chosen is marked, the others can be picked
    function refresh() {
        var current = valueOf(featured())

        $('.lm-featured-pick').each(function () {
            var $button = $(this),
                isFeatured = current !== '' && valueOf($button.closest(FINDER)) === current

            $button
                .toggleClass('is-featured', isFeatured)
                .prop('disabled', isFeatured)
                .attr('title', isFeatured
                    ? 'È l\'immagine delle card e degli elenchi nell\'app'
                    : 'Usa questa immagine nelle card e negli elenchi dell\'app')
                .find('span').text(isFeatured ? 'In evidenza' : 'Metti in evidenza')
        })
    }

    function addButtons() {
        var $featured = featured()
        if (!$featured.length) {
            return
        }

        // Below the file name: the box of the image makes room for it (see the CSS)
        $(FINDER).not($featured).not('.is-preview').each(function () {
            var $object = $(this).find('.find-object').first()

            if ($object.length && !$object.children('.lm-featured-pick').length) {
                $object.addClass('lm-has-pick').append('<button type="button" class="btn btn-xs btn-default lm-featured-pick"><i class="icon-star"></i> <span></span></button>')
            }
        })

        refresh()
    }

    $(document).on('click', '.lm-featured-pick', function () {
        var $source = $(this).closest(FINDER),
            $target = featured(),
            finder = $target.data('oc.mediaFinder'),
            path = valueOf($source)

        if (!path || !finder) {
            return
        }

        finder.setValue(path)
        $target.find('[data-find-image]').attr('src', $source.find('[data-find-image]').attr('src'))
        $target.find('[data-find-error]').hide()
        finder.evalIsPopulated()

        var $field = $target.closest('[data-field-name="featured_image"]').addClass('lm-featured-changed')
        setTimeout(function () { $field.removeClass('lm-featured-changed') }, 1500)

        $.wn.flashMsg({
            text: 'Immagine in evidenza cambiata: salva la scheda per confermarla.',
            'class': 'success',
            interval: 4
        })
    })

    // Images chosen or removed in any field, the featured one included
    $(document).on('change', '[data-control="mediafinder"] [data-find-value]', refresh)

    $(document).render(addButtons)

}(window.jQuery);
