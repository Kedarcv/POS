<?= view('partial/header') ?>

<div class="panel panel-default">
    <div class="panel-heading"><strong>Administrator Data Tools</strong></div>
    <div class="panel-body">
        <?php if (session('success')): ?><div class="alert alert-success"><?= esc(session('success')) ?></div><?php endif; ?>
        <?php if (session('error')): ?><div class="alert alert-danger"><?= esc(session('error')) ?></div><?php endif; ?>

        <h4>Replace all stock with the old till's</h4>
        <p>
            Unpack the export from Retail Man POS and choose its <strong>stock.csv</strong> and <strong>sgroup.csv</strong>.
            You see what will happen first. Sales, customers and reports stay.
        </p>
        <?= form_open_multipart('admin_data/checkStock', ['class' => 'form-inline']) ?>
        <label for="stock_csv">stock.csv</label> <input id="stock_csv" type="file" name="stock" accept=".csv" style="display: inline-block;" required>
        <label for="groups_csv">sgroup.csv</label> <input id="groups_csv" type="file" name="groups" accept=".csv" style="display: inline-block;" required>
        <button class="btn btn-primary" type="submit">Check the files</button>
        <?= form_close() ?>

        <hr>
        <h4>Bring in the old till's customers and laybys</h4>
        <p>
            From the same export, choose <strong>debtors.csv</strong>, <strong>invoice.csv</strong> and <strong>invtrans.csv</strong>.
            You see what will happen first. You can load a newer export later: laybys paid on here are left alone.
        </p>
        <?= form_open_multipart('admin_data/checkAccounts', ['class' => 'form-inline']) ?>
        <label for="debtors_csv">debtors.csv</label> <input id="debtors_csv" type="file" name="debtors" accept=".csv" style="display: inline-block;" required>
        <label for="invoice_csv">invoice.csv</label> <input id="invoice_csv" type="file" name="invoices" accept=".csv" style="display: inline-block;" required>
        <label for="invtrans_csv">invtrans.csv</label> <input id="invtrans_csv" type="file" name="lines" accept=".csv" style="display: inline-block;" required>
        <button class="btn btn-primary" type="submit">Check the files</button>
        <?= form_close() ?>

        <hr>
        <?= form_open_multipart('admin_data/import', ['class' => 'form-inline']) ?>
        <label for="stock_file">Import stock Excel file</label>
        <input id="stock_file" type="file" name="stock_file" accept=".xls,.xlsx" required>
        <button class="btn btn-primary" type="submit">Import / Update Stock</button>
        <?= form_close() ?>

        <hr>
        <h4>Clear operational and stock data</h4>
        <p class="text-danger">
            This preserves users, roles, settings, tax configuration, and ZIMRA device data.
            It removes sales, receivings, expenses, inventory history, and stock items.
        </p>
        <?= form_open('admin_data/clear_operational') ?>
        <input type="text" name="confirmation" placeholder="CLEAR OPERATIONAL DATA" required>
        <button class="btn btn-danger" type="submit" onclick="return confirm('This cannot be undone. Continue?')">Clear Data</button>
        <?= form_close() ?>
    </div>
</div>

<?= view('partial/footer') ?>
