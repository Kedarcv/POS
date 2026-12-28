<?php
/**
 * Forgot password: a code by email, or a manager at the screen.
 *
 * @var string      $step      ask, code or manager
 * @var bool        $can_email
 * @var string      $username
 * @var string|null $error
 * @var string|null $notice
 * @var array       $config
 */
$theme = in_array($config['theme'] ?? '', ['', 'paper', 'readable'], true) ? 'flatly' : $config['theme'];
$field = static function (string $name, string $label, string $type = 'text', string $value = '', string $more = ''): string {
    return '<div class="form-floating"><input class="form-control" id="' . $name . '" name="' . $name . '" type="' . $type . '" value="' . esc($value, 'attr')
        . '" placeholder="' . esc($label, 'attr') . '" required ' . $more . '><label for="' . $name . '">' . esc($label) . '</label></div>';
};
$newPassword = $field('password', lang('Login.new_password'), 'password', '', 'minlength="8" autocomplete="new-password"')
    . $field('repeat_password', lang('Login.repeat_password'), 'password', '', 'minlength="8" autocomplete="new-password"');
?>
<!doctype html>
<html lang="<?= current_language_code() ?>">

<head>
    <meta charset="utf-8">
    <base href="<?= base_url() ?>">
    <title><?= esc($config['company']) . '&nbsp;|&nbsp;' . esc(lang('Login.forgot')) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="shortcut icon" type="image/svg+xml" href="images/favicon.svg">
    <link rel="stylesheet" href="resources/bootswatch5/<?= esc($theme, 'attr') ?>/bootstrap.min.css">
    <link rel="stylesheet" href="css/login.css?v=<?= filemtime(FCPATH . 'css/login.css') ?>">
</head>

<body class="bg-secondary-subtle d-flex flex-column">
    <main class="d-flex justify-content-around align-items-center flex-grow-1">
        <div class="bg-body shadow rounded m-3 p-4 reset-form" style="width:100%;max-width:460px;">
            <h3 class="text-center"><?= lang('Login.forgot') ?></h3>

            <?php if (! empty($error)) { ?><div class="alert alert-danger" role="alert"><?= esc($error) ?></div><?php } ?>
            <?php if (! empty($notice)) { ?><div class="alert alert-info" role="status"><?= esc($notice) ?></div><?php } ?>

            <?php if ($step === 'ask') { ?>
                <?= form_open('login/send_code') ?>
                    <?= $field('username', lang('Login.username'), 'text', $username, 'autofocus') ?>
                    <button class="btn btn-lg btn-primary w-100"><?= lang('Login.reset_send_code') ?></button>
                <?= form_close() ?>
            <?php } elseif ($step === 'code') { ?>
                <?= form_open('login/reset_password') ?>
                    <input type="hidden" name="method" value="code">
                    <input type="hidden" name="username" value="<?= esc($username, 'attr') ?>">
                    <?= $field('code', lang('Login.reset_code'), 'text', '', 'inputmode="numeric" maxlength="6" autocomplete="one-time-code" autofocus') ?>
                    <?= $newPassword ?>
                    <button class="btn btn-lg btn-primary w-100"><?= lang('Login.reset_save') ?></button>
                <?= form_close() ?>
                <p class="text-center mt-3 mb-0"><a href="<?= site_url('login/forgot') ?>"><?= lang('Login.reset_new_code') ?></a></p>
            <?php } ?>

            <?php if ($step !== 'code') { ?>
                <details <?= $step === 'manager' ? 'open' : '' ?> class="mt-3">
                    <summary class="mb-2"><?= lang('Login.reset_with_manager') ?></summary>
                    <p class="text-muted"><?= lang('Login.reset_manager_hint') ?></p>
                    <?= form_open('login/reset_password', ['autocomplete' => 'off']) ?>
                        <input type="hidden" name="method" value="manager">
                        <?= str_replace(['id="username"', 'for="username"'], ['id="reset_username"', 'for="reset_username"'], $field('username', lang('Login.username'), 'text', $username)) ?>
                        <?= $newPassword ?>
                        <?= $field('manager', lang('Login.reset_manager'), 'text', '', 'autocomplete="off"') ?>
                        <?= $field('manager_password', lang('Login.reset_manager_password'), 'password', '', 'autocomplete="off"') ?>
                        <button class="btn btn-lg btn-primary w-100"><?= lang('Login.reset_save') ?></button>
                    <?= form_close() ?>
                </details>
            <?php } ?>

            <p class="text-center mt-3 mb-0"><a href="<?= site_url('login') ?>"><?= lang('Login.reset_back') ?></a></p>
        </div>
    </main>
    <script src="<?= base_url('js/show-password.js') . '?v=' . filemtime(FCPATH . 'js/show-password.js') ?>" data-show="<?= esc(lang('Login.show_password'), 'attr') ?>" data-hide="<?= esc(lang('Login.hide_password'), 'attr') ?>"></script>
</body>

</html>
