/*
 * What is plugged into this PC besides the receipt printer: an A4 printer and a
 * cash box. A website may not reach them itself, so it asks the small program
 * that the Windows setup file installed, through beamlink: links.
 */
(function () {
    'use strict';
    let pc = {};
    try {
        pc = JSON.parse(localStorage.getItem('beamlink_pc')) || {};
    } catch (e) { /* not set up */ }

    const print = window.print.bind(window);
    const ownCable = () => window.cashBox && window.cashBox.saved();
    const direct = () => window.receiptPrinter && window.receiptPrinter.saved();

    // The page being printed, as the A4 window can open it again. None for pages that only exist once.
    function path() {
        const root = new URL(document.baseURI).pathname;
        const page = location.pathname.replace(/^\/index\.php/, '');
        const found = (page.startsWith(root) ? page.slice(root.length) : page.replace(/^\/+/, '')) + location.search;
        return /^sales\/complete/.test(found) || !/^[A-Za-z0-9\/_.?=&%-]+$/.test(found) ? null : found;
    }

    // Text as it may stand in a link. Windows does not pass on links over 2000 letters.
    function packed(text) {
        const bytes = new TextEncoder().encode(text.slice(0, 1200));
        return btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    window.tillPc = {
        a4: Boolean(pc.a4),
        // What somebody answered on the cash box page counts more than what the setup file was told.
        hasDrawer: () => Boolean(ownCable() || (pc.box ?? (pc.drawer || direct()))),
        useDrawer(yes) {
            pc.box = yes;
            localStorage.setItem('beamlink_pc', JSON.stringify(pc));
        },
        openDrawer(testing) {
            if (ownCable()) {
                return window.cashBox.open();
            }
            if (!testing && !window.tillPc.hasDrawer()) {
                return Promise.resolve();
            }
            if (direct()) {
                return window.receiptPrinter.drawer();
            }
            window.location.href = 'beamlink:drawer';
            return Promise.resolve();
        },
        // Whether the customers' job tickets have their own way to a printer on this PC.
        hasTickets: () => Boolean(direct() || pc.tickets),
        useTickets(yes) {
            pc.tickets = yes;
            localStorage.setItem('beamlink_pc', JSON.stringify(pc));
        },
        // Must be called from a click, or the browser may not pass the link on.
        printTicket(ticket) {
            if (direct()) {
                return window.receiptPrinter.ticket(ticket);
            }
            window.location.href = 'beamlink:ticket/' + packed([ticket.reference, ticket.head, ticket.body].join('\n'));
            return Promise.resolve();
        },
    };

    // In "BeamLink Till" everything prints on the receipt printer at once, so A4 pages go to the A4 window.
    if (pc.a4 && !window.beamlinkPrint) {
        window.print = function () {
            const page = path();
            if (page === null || document.getElementById('receipt_text') || document.getElementById('pay_ticket')) {
                print();
            } else {
                window.location.href = 'beamlink:a4/' + page;
            }
        };
    }
    if (location.hash === '#print') {
        window.addEventListener('load', () => {
            history.replaceState(null, '', location.pathname + location.search);
            print();
        });
    }
})();
