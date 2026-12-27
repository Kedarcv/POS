<?php
/**
 * @var list<object> $log
 */
$names = ['sent' => 'Sent to head office', 'received' => 'Received', 'local' => 'Added to the combined figures'];
if ($log === []) { ?>
    <div class="panel-body text-muted">Nothing has been synced yet.</div>
<?php } else { ?>
    <table class="table table-condensed" style="margin:0;">
        <thead><tr><th>When</th><th>What</th><th class="text-right">Records</th><th>Result</th></tr></thead>
        <tbody>
        <?php foreach ($log as $row) { ?>
            <tr>
                <td><?= esc(to_datetime(strtotime($row->created_at))) ?></td>
                <td><?= $names[$row->direction] ?? esc($row->direction) ?></td>
                <td class="text-right"><?= (int) $row->records ?></td>
                <td><?= $row->status === 'ok' ? '<span class="text-success">OK</span>' : '<span class="text-danger">' . esc($row->message) . '</span>' ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
<?php }
