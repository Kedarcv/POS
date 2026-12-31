<?php
/**
 * Top of an A4 invoice or receipt voucher: logo, shop details, and what the paper is.
 *
 * @var string                $title
 * @var array<string, string> $facts such as number and date
 * @var array                 $config
 */
$uploaded = trim((string) ($config['company_logo'] ?? ''));
$logo     = $uploaded !== '' && is_file(FCPATH . 'uploads/' . $uploaded) ? 'uploads/' . rawurlencode($uploaded) : 'images/logo.png';

// Mobile numbers (077..., 26377...) are labelled apart from the landline.
$phones = array_map(
    static fn (string $number): string => (preg_match('/^(\+?263|0)7/', preg_replace('/[^\d+]/', '', $number)) === 1 ? 'CELL: ' : 'TEL: ') . $number,
    array_filter(array_map('trim', preg_split('#[/,;|]#', (string) $config['phone']))),
);
?>
<div class="doc-head">
    <div class="doc-shop">
        <img src="<?= base_url($logo) ?>" alt="<?= esc((string) $config['company'], 'attr') ?>">
        <div>
            <strong><?= esc((string) $config['company']) ?></strong><br>
            <?= nl2br(esc((string) $config['address'])) ?>
            <?php foreach ($phones as $phone) { ?><br><?= esc($phone) ?><?php } ?>
            <?php if (trim((string) $config['email']) !== '') { ?><br><span class="doc-email"><?= esc($config['email']) ?></span><?php } ?>
        </div>
    </div>
    <div class="doc-title">
        <h1><?= esc($title) ?></h1>
        <table><?php foreach (array_filter($facts, static fn (string $fact): bool => $fact !== '') as $label => $fact) { ?><tr><td><?= esc($label) ?>:</td><th><?= esc($fact) ?></th></tr><?php } ?></table>
    </div>
</div>
