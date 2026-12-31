<?php
/**
 * Shop, address, time printed, report name and what it covers.
 *
 * @var string       $title
 * @var list<string> $lines what the report covers, one per line
 * @var array        $config
 */
use App\Models\Branch;

$company = trim((string) $config['company']);
$branch  = trim((string) (model(Branch::class)->getSelf()->name ?? ''));
?>
<div class="paper-head">
    <div class="company"><?= esc($company) ?></div>
    <?php if ($branch !== '' && strcasecmp($branch, $company) !== 0) { ?><div class="branch"><?= esc($branch) ?></div><?php } ?>
    <div class="address"><?= nl2br(esc((string) $config['address'])) ?></div>
    <div class="printed"><?= to_date(time()) ?><br><?= date('H:i') ?></div>
    <h1>
        <?= esc($title) ?>
        <?php foreach (array_filter($lines) as $line) { ?><br><?= esc($line) ?><?php } ?>
    </h1>
</div>
