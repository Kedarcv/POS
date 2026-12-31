<?php
/**
 * @var array $config
 */
?>

<?= form_open('config/saveMessage/', ['id' => 'message_config_form', 'enctype' => 'multipart/form-data', 'class' => 'form-horizontal']) ?>
    <div id="config_wrapper">
        <fieldset id="config_info">

            <div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
            <ul id="message_error_message_box" class="error_message_box"></ul>

            <div class="form-group form-group-sm">
                <label class="col-xs-2 control-label">WhatsApp</label>
                <div class="col-xs-8">
                    <?php if (\App\Libraries\Whatsapp::isSetUp()) { ?>
                        <p class="form-control-static"><span class="label label-success">Set up</span> The chatbot, layby reminders and print job messages are on.</p>
                        <?php if (\App\Libraries\Whatsapp::setting('WHATSAPP_APP_SECRET') === '') { ?><p class="text-danger">The app secret is missing, so customers' messages are refused and the chatbot can't answer.</p><?php } ?>
                    <?php } else { ?>
                        <p class="form-control-static"><span class="label label-default">Not set up</span> No messages are sent. The keys are entered on the server; the steps are in INSTALL.md.</p>
                    <?php } ?>
                    <p>WhatsApp must approve these three messages before customers get them. In WhatsApp Manager, add each one as a <strong>Utility</strong> template in <strong>English</strong>, with exactly this name and text:</p>
                    <?php foreach (\App\Libraries\Whatsapp::TEMPLATES as $template) { ?>
                        <p><code><?= esc($template['name']) ?></code><br><?= esc($template['text']) ?></p>
                    <?php } ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.msg_msg'), 'msg_msg', ['class' => 'control-label col-xs-2']) ?>
                <div class="col-xs-4">
                    <?= form_textarea([
                        'name'        => 'msg_msg',
                        'id'          => 'msg_msg',
                        'class'       => 'form-control input-sm',
                        'value'       => $config['msg_msg'],
                        'placeholder' => lang('Config.msg_msg_placeholder')
                    ]) ?>
                    <span class="help-block">Default message template used when sending WhatsApp messages to customers.</span>
                </div>
            </div>

            <?= form_submit([
                'name'  => 'submit_message',
                'id'    => 'submit_message',
                'value' => lang('Common.submit'),
                'class' => 'btn btn-success btn-sm pull-right'
            ]) ?>

        </fieldset>
    </div>
<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        $('#message_config_form').validate($.extend(form_support.handler, {

            errorLabelContainer: "#message_error_message_box",

            rules: {
                msg_msg: { required: false }
            }
        }));
    });
</script>
