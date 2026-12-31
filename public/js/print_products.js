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
