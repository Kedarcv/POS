<?php
/**
 * Says at once when chosen files are too big, instead of after a long upload.
 */
use App\Models\Printjobfile;
?>
<script>
$(document).on('submit', 'form', function (e) {
    var total = 0, big = '';
    $(this).find('input[data-job-files]').each(function () {
        $.each(this.files, function (i, file) {
            total += file.size;
            if (file.size > <?= Printjobfile::MAX_MB * 1024 * 1024 ?>) { big = file.name; }
        });
    });
    var problem = big ? big + ' is larger than <?= Printjobfile::MAX_MB ?> MB.' : (total > <?= Printjobfile::MAX_TOTAL_MB * 1024 * 1024 ?> ? 'Add these files in smaller groups: up to <?= Printjobfile::MAX_TOTAL_MB ?> MB at a time.' : '');
    if (problem) {
        e.preventDefault();
        $.notify({message: problem}, {type: 'danger'});
    } else if (total > 0) {
        $(this).find('button').prop('disabled', true).last().text('Uploading…');
    }
});
</script>
