// The site side of the A4 printer and cash box: which link it asks the Windows helper for.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/till_pc.js', import.meta.url), 'utf8');

function open(pathname, { pc = null, cable = false, receipt = false, search = '', hash = '', base = 'https://shop.test/' } = {}) {
    const seen = { printed: 0, went: null };
    const store = { beamlink_pc: pc ? JSON.stringify(pc) : null };
    const location = { pathname, search, hash, get href() { return ''; }, set href(link) { seen.went = link; } };
    const window = { location, print: () => { seen.printed++; }, addEventListener: (name, run) => run() };
    if (cable) { window.cashBox = { saved: () => ({}), open: async () => { seen.went = 'cable'; } }; }
    vm.runInNewContext(source, {
        window, location, URL, TextEncoder, btoa,
        history: { replaceState() {} },
        document: { baseURI: base, getElementById: () => (receipt ? {} : null) },
        localStorage: { getItem: (key) => store[key] ?? null, setItem: (key, value) => { store[key] = value; } },
    });
    return { window, seen, store };
}

test('A4 pages go to the A4 window and receipts stay', () => {
    const invoice = open('/sales/invoice/12', { pc: { a4: true } });
    invoice.window.print();
    assert.deepEqual(invoice.seen, { printed: 0, went: 'beamlink:a4/sales/invoice/12' });
    const report = open('/pos/reports/end_of_day', { pc: { a4: true }, search: '?date=2026-12-29', base: 'https://shop.test/pos/' });
    report.window.print();
    assert.equal(report.seen.went, 'beamlink:a4/reports/end_of_day?date=2026-12-29');
    for (const page of [open('/sales/receipt/12', { pc: { a4: true }, receipt: true }), open('/sales/complete', { pc: { a4: true } }), open('/sales/invoice/12')]) {
        page.window.print();
        assert.deepEqual(page.seen, { printed: 1, went: null });
    }
});

test('the A4 window prints the page it was opened for', () => {
    assert.equal(open('/sales/invoice/12', { hash: '#print' }).seen.printed, 1);
});

test('the cash box only opens where there is one', async () => {
    const none = open('/sales');
    await none.window.tillPc.openDrawer();
    assert.equal(none.window.tillPc.hasDrawer(), false);
    assert.equal(none.seen.went, null);
    const till = open('/sales', { pc: { drawer: true } });
    await till.window.tillPc.openDrawer();
    assert.equal(till.seen.went, 'beamlink:drawer');
});

test('testing the cash box works before it is set up, and the answer is kept', async () => {
    const page = open('/config/printer');
    await page.window.tillPc.openDrawer(true);
    assert.equal(page.seen.went, 'beamlink:drawer');
    page.window.tillPc.useDrawer(true);
    assert.equal(page.window.tillPc.hasDrawer(), true);
    assert.equal(JSON.parse(page.store.beamlink_pc).box, true);
    const off = open('/sales', { pc: { drawer: true, box: false } });
    await off.window.tillPc.openDrawer();
    assert.deepEqual([off.window.tillPc.hasDrawer(), off.seen.went], [false, null]);
});

test('a cash box on its own cable is opened directly', async () => {
    const till = open('/sales', { cable: true });
    assert.equal(till.window.tillPc.hasDrawer(), true);
    await till.window.tillPc.openDrawer();
    assert.equal(till.seen.went, 'cable');
});

test('a job ticket goes to the printer chosen on this PC, with its details in the link', async () => {
    const page = open('/printjobs/view/5');
    assert.equal(page.window.tillPc.hasTickets(), false);
    await page.window.tillPc.printTicket({ reference: 'PRINT-2026-012', head: 'BEAMLINK', body: 'Customer: Moyo?>\nQuantity: 2' });
    const packed = page.seen.went.replace('beamlink:ticket/', '');
    assert.match(packed, /^[A-Za-z0-9_-]+$/);
    assert.equal(Buffer.from(packed, 'base64url').toString(), 'PRINT-2026-012\nBEAMLINK\nCustomer: Moyo?>\nQuantity: 2');
    page.window.tillPc.useTickets(true);
    assert.equal(page.window.tillPc.hasTickets(), true);
    const long = open('/printjobs/view/5');
    await long.window.tillPc.printTicket({ reference: 'P', head: 'B', body: 'x'.repeat(5000) });
    assert.ok(long.seen.went.length < 1900);
});

test('the ticket for a printer on its own cable has a barcode the till can scan', () => {
    const script = readFileSync(new URL('../../public/js/receipt_printer.js', import.meta.url), 'utf8');
    const window = {};
    vm.runInNewContext(script, { window, navigator: {}, TextEncoder, localStorage: { getItem: () => null } });
    const text = Buffer.from(window.receiptPrinter.ticketBytes({ reference: 'PRINT-2026-012', head: 'BEAMLINK', body: 'Quantity: 2' })).toString('latin1');
    assert.ok(text.includes('\x1dkI\x10{BPRINT-2026-012'));
    assert.ok(text.includes('Quantity: 2\n'));
});
