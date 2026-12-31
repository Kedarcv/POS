<style>
    .doc { width: 820px; max-width: 100%; margin: 20px auto; padding: 24px 30px; background: #fff; border: 1px solid #e1e4e8; color: #111; font-family: Arial, Helvetica, sans-serif; font-size: 13px; }
    .doc-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
    .doc-shop { display: flex; align-items: center; gap: 22px; padding-bottom: 12px; border-bottom: 2px solid #1e8fd5; line-height: 1.3; }
    .doc-shop img { width: 200px; height: auto; }
    .doc-shop > div { text-transform: uppercase; font-weight: 600; }
    .doc-shop .doc-email { text-transform: none; }
    .doc-title { flex: none; }
    .doc-title h1 { margin: 0 0 8px; font-size: 22px; font-weight: 700; font-style: italic; }
    .doc-title td, .doc-title th { padding: 2px 16px 2px 0; text-align: left; }
    .doc-bar { margin-top: 24px; padding: 5px; background: #2a5aa0; color: #fff; text-align: center; font-weight: 700; font-style: italic; font-size: 15px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    @media print {
        @page { size: A4 portrait; margin: 12mm; }
        .print_hide, #header, #footer, nav, .navbar, .topbar { display: none !important; }
        .doc { width: 100%; margin: 0; padding: 0; border: 0; }
    }
</style>
