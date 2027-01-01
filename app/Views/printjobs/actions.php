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
<?php if (! $is_print_operator) { ?>
<div class="modal fade" id="difficulty_modal" tabindex="-1" role="dialog" aria-labelledby="difficulty_title">
    <div class="modal-dialog modal-sm" role="document">
        <div class="modal-content">
            <div class="modal-header"><h4 class="modal-title" id="difficulty_title">How hard is this job?</h4></div>
            <div class="modal-body">
                <div style="display:grid;grid-template-columns:repeat(5,1fr);gap:8px;">
                    <?php for ($score = 1; $score <= \App\Libraries\Print_shop::HARDEST; $score++) { ?>
                        <button type="button" class="btn btn-default btn-lg pick-difficulty" style="padding:10px 0;" data-score="<?= $score ?>" aria-label="<?= $score . ' out of 10, ' . \App\Libraries\Print_performance::level($score) ?>"><?= $score ?></button>
                    <?php } ?>
                </div>
                <div class="text-muted" style="display:flex;justify-content:space-between;margin-top:8px;"><small>1 = easy</small><small>10 = very hard</small></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button></div>
        </div>
    </div>
</div>
<?php } ?>
<script>
(function ($) {
    // The board changes in place; other pages load again.
    function refresh(moved) {
        return window.refreshJobs ? window.refreshJobs(moved) : window.location.reload();
    }

    function send($button, path, data) {
        $button.prop('disabled', true);
        $.post({url: '<?= base_url('printjobs') ?>/' + path, data: data || {}, dataType: 'json'}).done(function (res) {
            if (res.success) {
                $.when(refresh($button.data('id'))).fail(function () { window.location.reload(); });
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
<?php if (! $is_print_operator) { ?>

    $(document).on('click', '.score-job', function (e) {
        e.stopPropagation();
        var $button = $(this);
        $('.pick-difficulty').off('click').on('click', function () {
            $('#difficulty_modal').modal('hide');
            send($button, 'difficulty/' + $button.data('id'), {difficulty: $(this).data('score')});
        });
        $('#difficulty_modal').modal('show');
    });
<?php } ?>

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

    if ($('#incoming_jobs, #my_jobs').length) {
        var known = null;
        setInterval(function () {
            if ($('.modal.in').length || document.hidden || window.beamlinkAlertOpen || $(document.activeElement).is('select')) { return; }
            $.getJSON('<?= base_url('printjobs/incoming') ?>').done(function (data) {
                if (known !== null && data.stamp !== known) { refresh(); }
                known = data.stamp;
            });
        }, 5000);
    }
})(jQuery);
</script>
