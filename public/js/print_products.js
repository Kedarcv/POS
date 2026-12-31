/*
 * The product box on every print job form. It searches the whole price list,
 * whatever type of job is chosen, because a job only gets a price when its
 * type and product are both on that list.
 *
 * options: $material, $type, products {type: [names]}, store() [names], changed(), appendTo
 */
window.printProducts = function (options) {
    'use strict';
    const $material = options.$material;
    const $type = options.$type;
    const key = (text) => $.trim(text).replace(/\s+/g, ' ').toLowerCase();
    const typeName = (type) => $.trim($type.find('option').filter((i, option) => option.value === type).text());
    const listed = [];
    $.each(options.products, (type, names) => names.forEach((name) => listed.push({label: name, value: name, type})));

    const matches = (item, term) => key(term).split(' ').every((word) => key(item.label).indexOf(word) !== -1);
    const here = (item) => item.type === $type.val();

    function find(term) {
        const typed = key(term) !== '';
        const found = listed.filter((item) => matches(item, term) && (typed || here(item)) && (here(item) || typeName(item.type) !== ''));
        const unlisted = options.store().filter((name) => !listed.some((item) => key(item.label) === key(name)))
            .map((name) => ({label: name, value: name, type: null})).filter((item) => matches(item, term));
        return found.filter(here).concat(found.filter((item) => !here(item)), unlisted);
    }

    function choose(item) {
        if (item.type !== null && !here(item)) {
            $type.val(item.type).trigger('change');
        }
        $material.val(item.value);
        options.changed();
    }

    $material.autocomplete({
        minLength: 0, delay: 0, appendTo: options.appendTo || null,
        source: (request, response) => response(find(request.term).slice(0, 60)),
        focus: () => false,
        select: (event, ui) => { choose(ui.item); return false; },
        // Typed instead of chosen: "bond" becomes the only product it can be.
        change: () => {
            const text = $material.val();
            if (key(text) === '' || listed.some((item) => here(item) && key(item.label) === key(text)) || options.store().some((name) => key(name) === key(text) && !listed.some((item) => key(item.label) === key(name)))) {
                return;
            }
            const found = find(text).filter((item) => item.type !== null);
            const mine = found.filter(here);
            const only = mine.length ? mine : found;
            if (only.length === 1) {
                choose(only[0]);
            }
        }
    }).on('click', () => $material.autocomplete('search', $material.val()));
    $material.autocomplete('instance')._renderItem = (ul, item) => {
        const about = item.type === null ? 'no price' : (here(item) ? '' : typeName(item.type));
        return $('<li>').append($('<div>').text(item.label).append(about === '' ? '' : $('<small class="text-muted">').text('  ' + about))).appendTo(ul);
    };
};

/*
 * Sizes in mm, cm or m. Jobs are always saved in mm: the named box keeps the
 * mm and is hidden, and people type in a box beside it in the unit they chose.
 * Changing the unit keeps the real size, so 1500 mm becomes 1.5 m.
 */
$(() => {
    'use strict';
    const PER = {mm: 1, cm: 10, m: 1000};
    const remembered = () => { try { return localStorage.getItem('print_size_unit'); } catch (e) { return null; } };
    const tidy = (number) => String(parseFloat(number.toFixed(4)));

    $('[data-size-unit]').each((i, select) => {
        const $unit = $(select);
        const $form = $unit.closest('form');
        const $about = $form.find('[data-size-about]');
        if (PER[remembered()]) {
            $unit.val(remembered());
        }
        const boxes = ['width_mm', 'height_mm'].map((name) => {
            const $mm = $form.find('[name="' + name + '"]');
            const $box = $mm.clone().removeAttr('name max').attr({min: 0, step: 'any', inputmode: 'decimal'}).insertAfter($mm);
            $mm.removeAttr('id min max step required').attr('type', 'hidden');
            const about = () => {
                const [w, h] = ['width_mm', 'height_mm'].map((field) => $form.find('[name="' + field + '"]').val());
                $about.text($unit.val() !== 'mm' && w && h ? '= ' + w + ' × ' + h + ' mm' : '');
            };
            const show = () => { $box.val($mm.val() === '' ? '' : tidy($mm.val() / PER[$unit.val()])); about(); };
            const keep = () => {
                const typed = parseFloat($box.val());
                const mm = typed > 0 ? String(Math.max(1, Math.round(typed * PER[$unit.val()]))) : '';
                if (mm !== $mm.val()) {
                    $mm.val(mm).trigger('change');
                }
                about();
            };
            $box.on('input change', (event) => { event.stopPropagation(); keep(); });
            show();
            return {show, keep};
        });
        $unit.on('change', () => {
            try { localStorage.setItem('print_size_unit', $unit.val()); } catch (e) { /* only not remembered */ }
            boxes.forEach((box) => box.show());
        });
        // An emptied form also forgets the hidden mm, but not the chosen unit.
        $form.on('reset', () => {
            const unit = $unit.val();
            setTimeout(() => { $unit.val(unit); boxes.forEach((box) => box.keep()); }, 0);
        });
    });
});
