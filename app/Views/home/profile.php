<?php
/**
 * Who is signed in, and changing the password.
 *
 * @var object $person_info
 */
$name    = trim($person_info->first_name . ' ' . $person_info->last_name);
$details = ['Name' => $name, 'Username' => $person_info->username, 'Phone' => $person_info->phone_number, 'Email' => $person_info->email];
?>
<?= view('partial/header') ?>

<h3 style="margin-top:0;"><span class="glyphicon glyphicon-user"></span> <?= esc($name) ?></h3>
<div class="row">
    <div class="col-md-5">
        <div class="panel panel-default">
            <div class="panel-heading">Your details</div>
            <table class="table" style="margin:0;"><tbody>
                <?php foreach ($details as $label => $text) { ?>
                    <tr><th style="width:110px;"><?= $label ?></th><td><?= trim((string) $text) === '' ? '<span class="text-muted">Not filled in</span>' : esc($text) ?></td></tr>
                <?php } ?>
            </tbody></table>
            <div class="panel-body text-muted">A manager can change these under Employees. The email address is where the code goes when you forget your password.</div>
        </div>
    </div>
    <div class="col-md-7">
        <div class="panel panel-default">
            <div class="panel-heading"><?= lang('Employees.change_password') ?></div>
            <div class="panel-body">
                <?= form_open('home/save/' . (int) $person_info->person_id, ['id' => 'password_form']) ?>
                    <input type="hidden" name="username" value="<?= esc($person_info->username, 'attr') ?>" autocomplete="username">
                    <?php foreach (['current_password' => ['Employees.current_password', 'current-password'], 'password' => ['Employees.password', 'new-password'], 'repeat_password' => ['Employees.repeat_password', 'new-password']] as $field => [$label, $fill]) { ?>
                        <div class="form-group">
                            <label for="<?= $field ?>"><?= lang($label) ?></label>
                            <div class="input-group">
                                <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                                <input type="password" class="form-control input-sm" id="<?= $field ?>" name="<?= $field ?>" autocomplete="<?= $fill ?>" minlength="8" required>
                            </div>
                        </div>
                    <?php } ?>
                    <div id="password_result" role="alert"></div>
                    <button class="btn btn-primary">Save new password</button>
                <?= form_close() ?>
            </div>
        </div>
    </div>
</div>
<script src="<?= base_url('js/show-password.js') . '?v=' . filemtime(FCPATH . 'js/show-password.js') ?>" data-show="<?= esc(lang('Login.show_password'), 'attr') ?>" data-hide="<?= esc(lang('Login.hide_password'), 'attr') ?>"></script>
<script>
$(function () {
    $('#password_form').on('submit', function (e) {
        e.preventDefault();
        var form = this, $button = $(form).find('button.btn-primary');
        function tell(ok, text) { $('#password_result').attr('class', 'alert alert-' + (ok ? 'success' : 'danger')).text(text); }
        if (form.password.value !== form.repeat_password.value) {
            return tell(false, <?= json_encode(lang('Employees.password_must_match')) ?>);
        }
        if (form.password.value === form.current_password.value) {
            return tell(false, <?= json_encode(lang('Employees.password_not_must_match')) ?>);
        }
        $button.prop('disabled', true);
        $.post({url: form.action, data: $(form).serialize(), dataType: 'json'})
            .done(function (r) { tell(r.success, r.message); if (r.success) { form.reset(); } })
            .fail(function () { tell(false, 'The password was not changed. Reload the page and try again.'); })
            .always(function () { $button.prop('disabled', false); });
    });
});
</script>
<?= view('partial/footer') ?>
