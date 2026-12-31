<?php
/**
 * The people the print shop works for: contact details only, no money.
 *
 * @var string       $title
 * @var string       $search
 * @var int          $page
 * @var int          $pages
 * @var int          $total
 * @var list<object> $clients
 */
$fields = ['first_name' => ['First name', 'text', 255], 'last_name' => ['Last name', 'text', 255], 'company_name' => ['Company', 'text', 255], 'phone_number' => ['Phone', 'tel', 40], 'email' => ['Email', 'email', 255], 'address_1' => ['Address', 'text', 255]];
?>
<?= view('partial/header') ?>
<div class="clearfix" style="margin-bottom:12px;">
    <button type="button" class="btn btn-success pull-right" id="add_client"><span class="glyphicon glyphicon-plus"></span> Add client</button>
    <h3 style="margin:0;"><?= esc($title) ?></h3>
</div>
<?= view('partial/flash') ?>

<?= form_open('printjobs/clients', ['method' => 'get', 'class' => 'form-inline', 'style' => 'margin-bottom:12px;']) ?>
    <input class="form-control" type="search" name="q" value="<?= esc($search, 'attr') ?>" placeholder="Name, company or phone" aria-label="Search clients">
    <button class="btn btn-default">Search</button>
    <span class="text-muted" id="client_total" style="margin-left:8px;"><?= $total ?> <?= $total === 1 ? 'client' : 'clients' ?></span>
<?= form_close() ?>

<div id="client_list">
<div class="table-responsive">
<table class="table table-striped">
    <thead><tr><th>Name</th><th>Company</th><th>Phone</th><th>Email</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($clients as $client) { ?>
        <tr>
            <td><strong><?= esc(trim($client->first_name . ' ' . $client->last_name)) ?></strong></td>
            <td><?= esc((string) $client->company_name) ?></td>
            <td><?= esc((string) $client->phone_number) ?></td>
            <td><?= esc((string) $client->email) ?></td>
            <td class="text-right" style="white-space:nowrap;">
                <a class="btn btn-xs btn-primary" href="<?= base_url('printjobs/mine?client=' . (int) $client->person_id) ?>">New job</a>
                <button type="button" class="btn btn-xs btn-default edit-client" data-id="<?= (int) $client->person_id ?>"<?php foreach (array_keys($fields) as $field) { ?> data-<?= $field ?>="<?= esc((string) $client->{$field}, 'attr') ?>"<?php } ?>>Edit</button>
            </td>
        </tr>
    <?php } ?>
    <?php if ($clients === []) { ?><tr><td colspan="5" class="text-center text-muted">No clients found.</td></tr><?php } ?>
    </tbody>
</table>
</div>
<?php if ($pages > 1) { ?>
<div class="text-center">
    <?php if ($page > 1) { ?><a class="btn btn-default" href="<?= base_url('printjobs/clients?' . esc(http_build_query(['q' => $search, 'page' => $page - 1]), 'attr')) ?>">Previous</a><?php } ?>
    <span style="margin:0 10px;">Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages) { ?><a class="btn btn-default" href="<?= base_url('printjobs/clients?' . esc(http_build_query(['q' => $search, 'page' => $page + 1]), 'attr')) ?>">Next</a><?php } ?>
</div>
<?php } ?>
</div>

<div class="modal fade" id="client_modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <?= form_open('printjobs/clients', ['id' => 'client_form']) ?>
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button><h4 class="modal-title" id="client_title">Add client</h4></div>
        <div class="modal-body">
            <?php foreach ($fields as $field => [$label, $type, $length]) { ?>
                <div class="form-group"><label for="client_<?= $field ?>"><?= $label ?></label><input class="form-control" type="<?= $type ?>" id="client_<?= $field ?>" name="<?= $field ?>" maxlength="<?= $length ?>" <?= $field === 'first_name' ? 'required' : '' ?>></div>
            <?php } ?>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button><button class="btn btn-success">Save</button></div>
    <?= form_close() ?>
</div></div></div>
<script>
$(function () {
    var address = <?= json_encode(base_url('printjobs/clients')) ?>, fields = <?= json_encode(array_keys($fields)) ?>;
    function open(button) {
        $('#client_title').text(button ? 'Edit client' : 'Add client');
        $('#client_form').attr('action', address + (button ? '/' + button.data('id') : ''));
        fields.forEach(function (field) { $('#client_' + field).val(button ? button.attr('data-' + field) : ''); });
        $('#client_modal').modal('show');
    }
    // The list follows what is typed.
    var typing, $search = $('input[name="q"]');
    $search.on('input', function () {
        clearTimeout(typing);
        typing = setTimeout(function () {
            $.get(address, {q: $search.val()}).done(function (page) {
                var $page = $($.parseHTML(page));
                $('#client_list').replaceWith($page.find('#client_list'));
                $('#client_total').text($page.find('#client_total').text());
            });
        }, 250);
    });
    $('#add_client').on('click', function () { open(null); });
    $(document).on('click', '.edit-client', function () { open($(this)); });
    $('#client_modal').on('shown.bs.modal', function () { $('#client_first_name').trigger('focus'); });
});
</script>
<?= view('partial/footer') ?>
