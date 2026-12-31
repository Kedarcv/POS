/*
 * Prints receipts straight from the browser to a cable (USB) receipt printer
 * that understands ESC/POS, without the print window. The choice belongs to
 * this computer, so it is kept in the browser and not in the shop's settings.
 */
(function () {
    'use strict';
    const KEY = 'beamlink_receipt_printer';
    const WINDOWS_HOLDS_IT = 'Windows is already using this printer, so the browser cannot take it over. Use "Print through Windows" instead: it prints on the same cable.';
    const BOX = 'beamlink_cash_box';
    // Opens the box. The two codes are for its two possible plugs.
    const OPEN = new Uint8Array([0x1b, 0x70, 0, 25, 250, 0x1b, 0x70, 1, 25, 250]);
    let queue = Promise.resolve();

    function saved(key = KEY) {
        try {
            return JSON.parse(localStorage.getItem(key)) || null;
        } catch (e) {
            return null;
        }
    }

    const matches = (device, info) => device.vendorId === info.vendorId && device.productId === info.productId && (info.serial || '') === (device.serialNumber || '');

    // The way into the printer: an interface with an outgoing bulk endpoint.
    function outlet(device) {
        const found = [];
        device.configuration.interfaces.forEach((face) => face.alternates.forEach((alternate) => {
            const endpoint = alternate.endpoints.find((e) => e.direction === 'out' && e.type === 'bulk');
            if (endpoint) {
                found.push({face: face.interfaceNumber, alternate: alternate.alternateSetting, endpoint: endpoint.endpointNumber, printer: alternate.interfaceClass === 7});
            }
        }));
        return found.find((o) => o.printer) || found[0];
    }

    async function usbSend(device, bytes) {
        try {
            await device.open();
            if (device.configuration === null) {
                await device.selectConfiguration(1);
            }
            const out = outlet(device);
            if (!out) {
                throw new Error('That device is not a printer.');
            }
            await device.claimInterface(out.face);
            if (out.alternate) {
                await device.selectAlternateInterface(out.face, out.alternate);
            }
            for (let at = 0; at < bytes.length; at += 4096) {
                const result = await device.transferOut(out.endpoint, bytes.slice(at, at + 4096));
                if (result.status !== 'ok') {
                    throw new Error('The printer stopped. Check the paper and the cover.');
                }
            }
        } catch (e) {
            throw e.name === 'SecurityError' || /access denied|unable to claim/i.test(e.message) ? new Error(WINDOWS_HOLDS_IT) : e;
        } finally {
            if (device.opened) {
                await device.close().catch(() => {});
            }
        }
    }

    async function serialSend(port, bytes) {
        await port.open({baudRate: 9600});
        const writer = port.writable.getWriter();
        try {
            await writer.write(bytes);
        } finally {
            writer.releaseLock();
            await port.close();
        }
    }

    async function send(bytes) {
        const info = saved();
        if (!info) {
            throw new Error('No printer is connected to this browser.');
        }
        if (info.kind === 'usb') {
            const device = (await navigator.usb.getDevices()).find((d) => matches(d, info));
            if (!device) {
                throw new Error('The printer was not found. Check that it is on and the cable is in.');
            }
            return usbSend(device, bytes);
        }
        return serialSend(await savedPort(info, 'printer'), bytes);
    }

    async function savedPort(info, what) {
        const port = (await navigator.serial.getPorts()).find((p) => {
            const at = p.getInfo();
            return at.usbVendorId === info.vendorId && at.usbProductId === info.productId;
        });
        if (!port) {
            throw new Error('The ' + what + ' was not found. Check that it is on and the cable is in.');
        }
        return port;
    }

    function picture(rows) {
        const scale = 6;
        const width = Math.ceil(rows[0].length * scale / 8);
        const height = rows.length * scale;
        const bytes = [0x1b, 0x61, 1, 0x1d, 0x76, 0x30, 0, width & 255, width >> 8, height & 255, height >> 8];
        rows.forEach((row) => {
            const line = new Array(width).fill(0);
            [...row].forEach((bit, x) => {
                for (let dot = x * scale; bit === '1' && dot < (x + 1) * scale; dot++) {
                    line[dot >> 3] |= 0x80 >> (dot & 7);
                }
            });
            for (let i = 0; i < scale; i++) {
                bytes.push(...line);
            }
        });
        return bytes.concat(0x0a, 0x1b, 0x61, 0);
    }

    function receipt(text, qr, cut) {
        const plain = text.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[\u2018\u2019]/g, "'").replace(/[\u201c\u201d]/g, '"').replace(/[\u2013\u2014]/g, '-').replace(/[^\n\x20-\x7e]/g, '?');
        const bytes = [0x1b, 0x40, ...new TextEncoder().encode(plain + '\n')].concat(qr && qr.length ? picture(qr) : [], [0x1b, 0x64, 7]);
        return new Uint8Array(cut ? bytes.concat(0x1d, 0x56, 0x42, 0) : bytes);
    }

    // The customer's ticket for a print job, with a barcode the till can scan. printer_setup.cmd makes the same one.
    function ticket(job) {
        const letters = (text) => [...new TextEncoder().encode(text.replace(/[^\n\x20-\x7e]/g, '?'))];
        return new Uint8Array([0x1b, 0x40, 0x1b, 0x61, 1, 0x1b, 0x45, 1, ...letters(job.head + '\n'), 0x1b, 0x45, 0, ...letters('Pay at the till with this ticket\n\n'),
            0x1d, 0x21, 0x11, ...letters(job.reference + '\n'), 0x1d, 0x21, 0, 0x0a,
            0x1d, 0x68, 90, 0x1d, 0x77, 2, 0x1d, 0x48, 0, 0x1d, 0x6b, 73, job.reference.length + 2, ...letters('{B' + job.reference),
            0x0a, 0x0a, 0x1b, 0x61, 0, ...letters(job.body + '\n'), 0x1b, 0x64, 7, 0x1d, 0x56, 0x42, 0]);
    }

    // A cash box with its own cable, which shows up as a serial (COM) port.
    window.cashBox = {
        possible: 'serial' in navigator,
        saved: () => saved(BOX),
        forget: () => localStorage.removeItem(BOX),
        // Must be called from a click: the browser shows its own list of devices.
        async connect() {
            const port = await navigator.serial.requestPort();
            const at = port.getInfo();
            await serialSend(port, OPEN);
            localStorage.setItem(BOX, JSON.stringify({vendorId: at.usbVendorId, productId: at.usbProductId}));
        },
        open: async () => serialSend(await savedPort(saved(BOX), 'cash box'), OPEN),
    };

    window.receiptPrinter = {
        usb: 'usb' in navigator,
        serial: 'serial' in navigator,
        saved: () => saved(),
        receipt,
        forget: () => localStorage.removeItem(KEY),
        // Must be called from a click: the browser shows its own list of devices.
        async connect(kind) {
            let info;
            if (kind === 'usb') {
                const device = await navigator.usb.requestDevice({filters: [{classCode: 7}, {classCode: 255}]});
                info = {kind, vendorId: device.vendorId, productId: device.productId, serial: device.serialNumber || '', name: device.productName || 'USB printer'};
                // Find out now, not in front of a customer, whether it may be used.
                await usbSend(device, new Uint8Array([0x1b, 0x40]));
            } else {
                const port = await navigator.serial.requestPort();
                const at = port.getInfo();
                info = {kind, vendorId: at.usbVendorId, productId: at.usbProductId, name: 'Printer on a serial port'};
                await serialSend(port, new Uint8Array([0x1b, 0x40]));
            }
            localStorage.setItem(KEY, JSON.stringify(info));
            return info;
        },
        // The cash box hangs on the printer.
        drawer() {
            const job = queue.then(() => send(OPEN));
            queue = job.catch(() => {});
            return job;
        },
        ticketBytes: ticket,
        ticket(job) {
            const sent = queue.then(() => send(ticket(job)));
            queue = sent.catch(() => {});
            return sent;
        },
        // One receipt at a time.
        print(text, qr, cut) {
            const job = queue.then(() => send(receipt(text, qr, cut)));
            queue = job.catch(() => {});
            return job;
        },
    };
})();
