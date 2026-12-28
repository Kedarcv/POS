<?php
/**
 * Accept and move jobs from any print shop page, and pick up new jobs without
 * a manual refresh.
 */
?>
<div class="modal fade" id="job_note_modal" tabindex="-1" role="dialog" aria-labelledby="job_note_title">
    <div class="modal-dialog modal-sm" role="document">
        <form class="modal-content" id="job_note_form">
            <div class="modal-header"><h4 class="modal-title" id="job_note_title"></h4></div>
            <div class="modal-body">
                <label for="job_note">Note <span id="job_note_optional">(optional)</span></label>
                <textarea id="job_note" class="form-control" rows="3" maxlength="500"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<script>
(function ($) {
    function send($button, path, data) {
        $button.prop('disabled', true);
        $.post({url: '<?= base_url('printjobs') ?>/' + path, data: data || {}, dataType: 'json'}).done(function (res) {
            if (res.success) {
                window.location.reload();
                return;
            }
            $.notify({message: res.message}, {type: 'danger'});
            $button.prop('disabled', false);
        }).fail(function () {
            $.notify({message: 'Could not reach the server. Nothing was changed.'}, {type: 'danger'});
            $button.prop('disabled', false);
        });
    }

    $(document).on('click', '.accept-job', function (e) {
        e.stopPropagation();
        send($(this), 'accept/' + $(this).data('id'));
    });

    $(document).on('click', '.move-job', function (e) {
        e.stopPropagation();
        var $button = $(this);
        var move = {status: $button.data('next'), from: $button.data('from')};
        if (!$button.data('ask')) {
            send($button, 'update_status/' + $button.data('id'), move);
            return;
        }
        var needed = move.status === 'cancelled';
        $('#job_note_title').text($button.data('ask'));
        $('#job_note').val('').prop('required', needed);
        $('#job_note_optional').toggle(!needed);
        $('#job_note_form').off('submit').on('submit', function (event) {
            event.preventDefault();
            move.note = $('#job_note').val();
            $('#job_note_modal').modal('hide');
            send($button, 'update_status/' + $button.data('id'), move);
        });
        $('#job_note_modal').modal('show');
    });

    if ($('#incoming_jobs').length) {
        var known = $('.accept-job').map(function () { return $(this).data('id'); }).get().join();
        setInterval(function () {
            if ($('.modal.in').length || document.hidden) { return; }
            $.getJSON('<?= base_url('printjobs/incoming') ?>').done(function (data) {
                if (data.ids.join() !== known) { window.location.reload(); }
            });
        }, 10000);
    }
})(jQuery);
</script>
