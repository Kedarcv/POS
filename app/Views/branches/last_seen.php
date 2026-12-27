<?php
/**
 * @var object $branch
 */
if ($branch->last_seen_at === null) { ?>
    <span class="label label-default"><?= $branch->api_key_hash === null ? 'No key yet' : 'Not connected yet' ?></span>
<?php } else {
    $minutes        = (int) floor((time() - strtotime($branch->last_seen_at)) / 60);
    [$style, $text] = match (true) {
        $minutes < 5    => ['success', 'Online'],
        $minutes < 120  => ['warning', $minutes . ' min ago'],
        $minutes < 2880 => ['warning', intdiv($minutes, 60) . ' hours ago'],
        default         => ['danger', intdiv($minutes, 1440) . ' days ago'],
    }; ?>
    <span class="label label-<?= $style ?>" title="<?= esc($branch->last_seen_at, 'attr') ?>"><?= $text ?></span>
    <?php if ((int) $branch->pending_records > 0) { ?><small class="text-muted"><?= (int) $branch->pending_records ?> records still to come</small><?php } ?>
<?php }
