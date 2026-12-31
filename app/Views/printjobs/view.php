<?php
/**
 * Print Job Detail — Status Pipeline + Material Usage + Actions
 *
 * @var string $title
 * @var object $job
 * @var array $employees
 * @var object|null $customer
 * @var array $material_usage
 * @var array $materials
 * @var object|null $link      set when another computer works on this job too
 * @var string      $link_name
 */
use App\Models\Printjob;

$status_config = [
    'pending'     => ['label' => 'Pending',     'color' => '#94a3b8'],
    'designing'   => ['label' => 'Designing',   'color' => '#8b5cf6'],
    'proof_sent'  => ['label' => 'Proof Sent',  'color' => '#3b82f6'],
    'approved'    => ['label' => 'Approved',    'color' => '#22c55e'],
    'printing'    => ['label' => 'Printing',    'color' => '#f59e0b'],
    'finishing'   => ['label' => 'Finishing',   'color' => '#f97316'],
    'qc'          => ['label' => 'QC',          'color' => '#06b6d4'],
    'ready'       => ['label' => 'Ready',       'color' => '#22c55e'],
    'collected'   => ['label' => 'Collected',   'color' => '#64748b'],
    'cancelled'   => ['label' => 'Cancelled',   'color' => '#b42318'],
];

$all_statuses = array_diff(array_keys($status_config), ['cancelled']);
$current_index = array_search($job->status, $all_statuses);
$is_terminal = in_array($job->status, ['collected', 'cancelled']);
?>

<?= view('partial/header') ?>

<div class="row">
    <div class="col-xs-12">
        <h3 style="margin-top:0;">
            <a href="<?= base_url('printjobs') ?>" class="btn btn-default btn-sm" style="margin-right:8px;"><span class="glyphicon glyphicon-arrow-left"></span> Back</a>
            <?= esc($title) ?>
            <?php if ($job->priority === 'urgent'): ?><span class="label label-danger" style="font-size:0.5em;vertical-align:middle;">Urgent</span><?php endif; ?>
            <span class="label" style="background: <?= $status_config[$job->status]['color'] ?? '#999' ?>; font-size: 0.5em; vertical-align: middle;">
                <?= $status_config[$job->status]['label'] ?? $job->status ?>
            </span>
        </h3>
    </div>
</div>

<?= view('partial/flash') ?>
<?php $made_elsewhere = $link !== null && (int) $link->is_origin === 1; ?>
<?php if ($made_elsewhere): ?>
    <div class="alert alert-info"><?= (int) $link->acked_rev === 0 ? '<strong>Not delivered yet.</strong> It is sent to ' . esc($link_name) . ' as soon as both computers are connected.' : 'Made at ' . esc($link_name) . ($link->accepted_by_name !== '' ? ', by ' . esc($link->accepted_by_name) : '') . '. Progress is updated there and shows here by itself.' ?></div>
<?php elseif ($link !== null): ?>
    <div class="alert alert-info">From <?= esc($link_name) ?><?= $link->sent_by_name !== '' ? ', sent by ' . esc($link->sent_by_name) : '' ?><?= $link->customer_name !== '' ? ', for ' . esc($link->customer_name) : '' ?>. They see every change you make here.</div>
<?php endif; ?>
<?php if ($job->status === 'pending' && $job->accepted_at === null && ! $made_elsewhere): ?>
    <div class="alert alert-warning" style="display:flex;justify-content:space-between;align-items:center;">
        <?php $taker = array_values(array_filter($employees, static fn ($e): bool => (int) $e->person_id === (int) $job->assigned_to))[0] ?? null; ?>
        <span><?= $taker === null ? 'Nobody has accepted this job yet' : 'Waiting for ' . esc($taker->first_name . ' ' . $taker->last_name) . ' to accept this job' ?><?= $sender ? '. Sent by ' . esc($sender->first_name . ' ' . $sender->last_name) : '' ?>.</span>
        <?php if ($taker === null || (int) $taker->person_id === (int) session('person_id')): ?>
        <button type="button" class="btn btn-success accept-job" data-id="<?= (int) $job->id ?>"><span class="glyphicon glyphicon-ok"></span> Accept job</button>
        <?php endif; ?>
    </div>
<?php endif; ?>
<!-- Status Pipeline -->
<div class="row" style="margin-bottom: 15px;">
    <div class="col-xs-12">
        <div style="display: flex; gap: 4px; flex-wrap: wrap;">
            <?php foreach ($all_statuses as $i => $st): ?>
                <?php
                $is_current = ($st === $job->status);
                $is_past    = ($current_index !== false && $i < $current_index);
                $bg         = $is_current ? $status_config[$st]['color'] : ($is_past ? '#e9ecef' : '#f8f9fa');
                $fg         = $is_current ? '#fff' : ($is_past ? '#333' : '#aaa');
                ?>
                <button type="button"
                    class="btn btn-xs move-job <?= $is_current ? 'active' : '' ?>"
                    data-id="<?= (int) $job->id ?>" data-from="<?= $job->status ?>" data-next="<?= $st ?>" data-ask="Move to <?= $status_config[$st]['label'] ?>"
                    <?= $is_terminal || $is_current || ($made_elsewhere && $st !== 'collected') ? 'disabled' : '' ?>
                    style="background:<?= $bg ?>; color:<?= $fg ?>; border:1px solid #ccc; flex:1; min-width:80px; font-size:0.75em;">
                    <?= $status_config[$st]['label'] ?>
                </button>
                <?php if ($i < count($all_statuses) - 1): ?>
                    <span style="line-height:28px; color:#ccc;">&#9656;</span>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="row">
    <!-- Main Content -->
    <div class="col-xs-12 col-md-8">

        <!-- Specifications -->
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong>Specifications</strong>
                <?php if (! $is_print_operator): ?>
                <div class="pull-right">
                    <a href="<?= base_url('printjobs/edit/' . $job->id) ?>" class="btn btn-xs btn-default">
                        <i class="glyphicon glyphicon-pencil"></i> <?= lang('Common.edit') ?>
                    </a>
                </div>
                <?php elseif ($may_change): ?>
                <a href="<?= base_url('printjobs/mine/' . $job->id) ?>" class="btn btn-xs btn-default pull-right"><i class="glyphicon glyphicon-pencil"></i> <?= lang('Common.edit') ?></a>
                <?php endif; ?>
                <div class="clearfix"></div>
            </div>
            <div class="panel-body">
                <table class="table table-bordered table-condensed" style="margin-bottom:0;">
                    <tr>
                        <th style="width:25%;">Job Type</th>
                        <td><?= \App\Models\Printjob::typeLabel($job->job_type) ?></td>
                        <th style="width:15%;">Quantity</th>
                        <td><strong><?= (int) $job->quantity ?></strong></td>
                    </tr>
                    <tr>
                        <th>Dimensions</th>
                        <td><?= ($job->width_mm && $job->height_mm) ? $job->width_mm . ' × ' . $job->height_mm . ' mm' : '-' ?></td>
                        <th>Material</th>
                        <td><?= esc($job->material ?: '-') ?><?= (string) $job->print_method === '' ? '' : ' (' . esc($job->print_method) . ')' ?></td>
                    </tr>
                    <tr>
                        <th>Finish</th>
                        <td><?= lang('Printjobs.' . ($job->finish ?: 'none')) ?></td>
                        <th>Colors</th>
                        <td><?= lang('Printjobs.' . ($job->colors ?: 'full_color')) ?></td>
                    </tr>
                    <tr>
                        <th>Design File</th>
                        <td><?= $job->design_file_url ? '<a href="' . esc($job->design_file_url) . '" target="_blank"><i class="glyphicon glyphicon-file"></i> View</a>' : '-' ?></td>
                        <th>Proof</th>
                        <td>
                            <?php if ($job->proof_url): ?>
                                <a href="<?= esc($job->proof_url) ?>" target="_blank"><i class="glyphicon glyphicon-file"></i> View</a>
                                <?php if ($job->proof_approved): ?>
                                    <span class="label label-success">Approved</span>
                                <?php endif; ?>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>

        <!-- Process & Ink Estimate -->
        <?php if (! empty($process) && ! $is_print_operator): ?>
        <div class="panel panel-info">
            <div class="panel-heading"><strong><i class="glyphicon glyphicon-tint"></i> <?= esc($process->name) ?> — ink &amp; price estimate</strong>
                <?php if (! empty($job->ink_posted)): ?>
                    <span class="label label-success pull-right">ink drawn from stock</span>
                <?php else: ?>
                    <span class="label label-default pull-right">posts when job → printing</span>
                <?php endif; ?>
            </div>
            <div class="panel-body" style="padding:0;">
                <table class="table table-condensed" style="margin-bottom:0;">
                    <tr>
                        <th style="width:25%;"><?= lang('Printjobs.area') ?></th>
                        <td><?= $ink_estimate ? number_format($ink_estimate['area_m2'], 4) . ' m²' : '-' ?></td>
                        <th style="width:20%;"><?= lang('Printjobs.coverage') ?></th>
                        <td><?= $ink_estimate ? number_format($ink_estimate['coverage_pct'], 1) . '%' : '-' ?></td>
                    </tr>
                    <tr>
                        <th><?= lang('Printjobs.est_ink') ?></th>
                        <td><?= $ink_estimate ? number_format($ink_estimate['total_ml'], 1) . ' ml · ' . to_currency($ink_estimate['total_ink_cost']) : '-' ?></td>
                        <th><?= lang('Printjobs.est_substrate_cost') ?></th>
                        <td><?= $ink_estimate ? ($ink_estimate['substrate'] ? number_format($ink_estimate['substrate']['m2'], 3) . ' m² · ' . to_currency($ink_estimate['substrate_cost']) : '—') : '-' ?></td>
                    </tr>
                    <tr>
                        <th><?= lang('Printjobs.est_overhead') ?></th>
                        <td><?= $ink_estimate ? to_currency($ink_estimate['overhead_cost']) : '-' ?></td>
                        <th><?= lang('Printjobs.est_spoilage') ?></th>
                        <td><?= $ink_estimate ? to_currency($ink_estimate['spoilage_cost']) : '-' ?></td>
                    </tr>
                    <tr class="active">
                        <th><?= lang('Printjobs.est_total_cost') ?></th>
                        <td><strong><?= $ink_estimate ? to_currency($ink_estimate['total_cost']) : '-' ?></strong></td>
                        <th><?= lang('Printjobs.est_margin') ?></th>
                        <td>
                            <?php if ($ink_estimate): ?>
                                <strong style="color:<?= $ink_estimate['margin'] < 0 ? '#a94442' : 'inherit' ?>;">
                                    <?= to_currency($ink_estimate['margin']) ?> (<?= number_format($ink_estimate['margin_pct'], 1) ?>%)
                                </strong>
                            <?php else: ?>-<?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?= lang('Printjobs.suggested_price') ?></th>
                        <td><?= $ink_estimate ? to_currency($ink_estimate['suggested_price']) : '-' ?><?= $ink_estimate && $ink_estimate['floor_price'] > $ink_estimate['suggested_price'] ? ' <span class="text-danger" title="below cost-plus floor">▲ floor ' . to_currency($ink_estimate['floor_price']) . '</span>' : '' ?></td>
                        <th>Charged</th>
                        <td><strong><?= to_currency($job->total_cost) ?></strong></td>
                    </tr>
                </table>
                <?php if ($ink_estimate && ! empty($ink_estimate['channels'])): ?>
                <table class="table table-striped table-condensed" style="margin-bottom:0; font-size:12px;">
                    <thead><tr><th>Channel</th><th class="text-right">ml</th><th class="text-right">Cost</th><th>Stock item</th></tr></thead>
                    <tbody>
                    <?php foreach ($ink_estimate['channels'] as $c): ?>
                        <tr>
                            <td><?= esc($c['channel']) ?></td>
                            <td class="text-right"><?= number_format($c['ml'], 2) ?></td>
                            <td class="text-right"><?= to_currency($c['cost']) ?></td>
                            <td>
                                <?php if ($c['material_id'] === null): ?>
                                    <span class="text-danger">no material set</span>
                                <?php elseif ($c['item_id'] === null): ?>
                                    <span class="text-warning"><?= esc($c['material_name']) ?> (not linked to POS stock)</span>
                                <?php else: ?>
                                    <?= esc($c['material_name']) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Notes -->
        <?php if (! empty($job->notes)): ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Notes</strong></div>
            <div class="panel-body"><?= nl2br(esc($job->notes)) ?></div>
        </div>
        <?php endif; ?>

        <?= view('printjobs/files', ['job' => $job, 'attachments' => $attachments]) ?>

        <!-- Material Usage -->
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Material Usage</strong></div>
            <div class="panel-body" style="padding:0;">
                <?php if (! empty($material_usage)): ?>
                <table class="table table-striped table-condensed" style="margin-bottom:0;">
                    <thead>
                        <tr>
                            <th>Material</th>
                            <th>Quantity Used</th>
                            <th>Unit</th>
                            <?php if (! $is_print_operator): ?><th class="text-right">Cost</th><?php endif; ?>
                            <th>Source</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($material_usage as $mu): ?>
                        <tr>
                            <td><?= esc($mu->material_name) ?></td>
                            <td><?= number_format($mu->quantity_used, 2) ?></td>
                            <td><?= esc($mu->material_unit) ?></td>
                            <?php if (! $is_print_operator): ?><td class="text-right"><?= isset($mu->total_cost) && $mu->total_cost !== null ? to_currency((float) $mu->total_cost) : '-' ?></td><?php endif; ?>
                            <td>
                                <?php if ($mu->location_id !== null): ?>
                                    <span class="label label-info">Main stock</span>
                                <?php else: ?>
                                    <span class="label label-default">Print store</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <p class="text-muted text-center" style="padding:15px;">No materials logged for this job.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Add Material Usage -->
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Log Material Usage</strong></div>
            <div class="panel-body">
                <?= form_open('printjobs/add_material_usage/' . $job->id, 'class="form-inline"') ?>
                    <input type="search" class="form-control input-sm" id="material_filter" placeholder="Search materials" aria-label="Search materials" style="width:22%;">
                    <select name="material_id" id="usage_material" class="form-control input-sm" required style="width:32%;" aria-label="Material">
                        <option value="">-- Select Material --</option>
                        <?php foreach ($materials as $m): ?>
                            <option value="<?= $m->id ?>">
                                <?= esc($m->name) ?>
                                (<?= rtrim(rtrim(number_format((float) $m->available, 2), '0'), '.') ?> <?= esc($m->unit) ?><?= (float) $m->unit_cost > 0 && ! $is_print_operator ? ' · ' . to_currency((float) $m->unit_cost) . '/' . esc($m->unit) : '' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="quantity_used" class="form-control input-sm" placeholder="Qty" step="0.01" min="0.01" required style="width:18%;">
                    <label class="checkbox-inline" style="margin-left:8px;" title="Log even if it takes stock below zero">
                        <input type="checkbox" name="allow_negative" value="1"> allow negative
                    </label>
                    <button type="submit" class="btn btn-sm btn-primary"><i class="glyphicon glyphicon-plus"></i> Add</button>
                    <p class="help-block" style="margin-top:6px;">Uses the print store first. When it runs out, a material linked to a shop item is taken from the shop's stock and booked as an expense. Not on the list? <a href="<?= base_url('printjobs/materials') ?>">Take it from stock</a>.</p>
                <?= form_close() ?>
            </div>
        </div>
    </div>

    <!-- Sidebar -->
    <div class="col-xs-12 col-md-4">

        <!-- Reference and payment -->
        <?php
        $priced  = Printjob::hasPrice($job);
        $owed    = Printjob::owed($job);
        $asking  = (int) $job->design_asks > (int) $job->design_answers;
        ?>
        <div class="panel <?= $priced && $owed <= 0 ? 'panel-success' : 'panel-warning' ?>">
            <div class="panel-heading"><strong>Payment</strong></div>
            <div class="panel-body">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                    <div><small class="text-muted">Reference</small><br><strong style="font-size:1.2em;"><?= esc($job->job_number) ?></strong></div>
                    <a class="btn btn-primary print-ticket" href="<?= base_url('printjobs/slip/' . (int) $job->id) ?>" data-ticket="<?= esc(json_encode($ticket), 'attr') ?>"><span class="glyphicon glyphicon-print"></span> Print ticket</a>
                </div>
                <p style="margin:8px 0 0;">
                    <?php if ($asking) { ?>Waiting for the till to agree the design work.
                    <?php } elseif (! $priced) { ?>No price yet. The till sets it when the customer pays.
                    <?php } elseif ($owed <= 0) { ?><strong class="text-success"><span class="glyphicon glyphicon-ok"></span> Paid</strong>
                    <?php } else { ?><strong>Not paid<?= (float) $job->paid_amount > 0 ? ' in full' : '' ?><?= $is_print_operator ? '' : ': ' . to_currency($owed) . ' owed' ?>.</strong> The customer pays at the till with the reference.<?php } ?>
                </p>
            </div>
        </div>

        <!-- Design work -->
        <?php if (! $is_terminal || (int) $job->design_asks > 0): ?>
        <div class="panel <?= $asking ? 'panel-warning' : 'panel-default' ?>">
            <div class="panel-heading"><strong>Design work</strong></div>
            <div class="panel-body">
                <?php if ((int) $job->design_asks > 0) { ?><p><?= nl2br(esc((string) $job->design_note)) ?></p><?php } ?>
                <?php if ($asking && ! $is_print_operator && ($link === null || (int) $link->is_origin === 1)) { ?>
                    <?= form_open('printjobs/design_answer/' . (int) $job->id) ?>
                        <label for="design_fee">Design fee agreed with the customer</label>
                        <input class="form-control" type="number" id="design_fee" name="fee" min="0" step="0.01" value="0">
                        <div style="margin-top:8px;">
                            <button class="btn btn-success btn-sm" name="answer" value="approved">Approve</button>
                            <button class="btn btn-default btn-sm" name="answer" value="declined">Customer said no</button>
                        </div>
                    <?= form_close() ?>
                <?php } elseif ($asking) { ?>
                    <strong>Waiting for the till to answer.</strong>
                <?php } else { ?>
                    <?php if ((int) $job->design_asks > 0) { ?><p><strong><?= $job->design_answer === 'approved' ? 'Agreed. Go ahead.' : 'The customer said no. Print it as it is.' ?></strong><?= (float) $job->design_fee > 0 && ! $is_print_operator ? ' Fee: ' . to_currency($job->design_fee) : '' ?></p><?php } ?>
                    <?php if (! $made_elsewhere && ! in_array($job->status, ['ready', 'collected', 'cancelled'], true)) { ?>
                        <?= form_open('printjobs/design_request/' . (int) $job->id) ?>
                            <label for="design_note">Does the artwork need work before it can be printed?</label>
                            <textarea class="form-control" id="design_note" name="note" rows="2" maxlength="500" required placeholder="What has to be designed or fixed"></textarea>
                            <?php if (\App\Libraries\Whatsapp::isSetUp()) { ?><div class="checkbox"><label><input type="checkbox" name="tell_client" value="1" checked> Also tell the customer on WhatsApp</label></div><?php } ?>
                            <button class="btn btn-primary btn-sm" style="margin-top:8px;">Send back to the till</button>
                        <?= form_close() ?>
                        <small class="text-muted">The till agrees a design fee with the customer.</small>
                    <?php } ?>
                <?php } ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Pricing -->
        <?php if (! $is_print_operator): ?>
        <div class="panel panel-primary">
            <div class="panel-heading"><strong><?= lang('Printjobs.total') ?></strong></div>
            <div class="panel-body text-center" style="font-size:1.6em;">
                <?= (float) $job->total_cost > 0 ? to_currency($job->total_cost) : '<a class="text-danger" href="' . base_url('printjobs/edit/' . $job->id) . '">Add a price</a>' ?>
            </div>
            <table class="table table-condensed" style="margin-bottom:0;">
                <tr><th>Unit Cost</th><td class="text-right"><?= to_currency($job->unit_cost) ?></td></tr>
                <tr><th>Quantity</th><td class="text-right"><?= (int) $job->quantity ?></td></tr>
                <?php if ((float) $job->design_fee > 0): ?><tr><th>Design fee, included</th><td class="text-right"><?= to_currency($job->design_fee) ?></td></tr><?php endif; ?>
                <tr><th>Paid</th><td class="text-right"><?= to_currency($job->paid_amount) ?></td></tr>
                <?php if ($job->price_note): ?><tr><td colspan="2"><small class="text-muted"><?= esc($job->price_note) ?></small></td></tr><?php endif; ?>
            </table>
        </div>

        <?php endif; ?>

        <?php if (! $is_print_operator): ?>
        <!-- Difficulty -->
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Difficulty</strong></div>
            <div class="panel-body" style="display:flex;justify-content:space-between;align-items:center;">
                <span><?= $job->difficulty === null ? 'Not scored yet' : '<strong>' . (int) $job->difficulty . ' / 10</strong> ' . \App\Libraries\Print_performance::level((int) $job->difficulty) ?></span>
                <button type="button" class="btn btn-sm <?= $job->difficulty === null ? 'btn-primary' : 'btn-default' ?> score-job" data-id="<?= (int) $job->id ?>"><?= $job->difficulty === null ? 'Score this job' : 'Change' ?></button>
            </div>
        </div>
        <?php endif; ?>

        <!-- Assignment -->
        <div class="panel panel-default">
            <div class="panel-heading"><strong><?= lang('Printjobs.assigned_to') ?></strong></div>
            <div class="panel-body">
                <?php if ($is_print_operator || $made_elsewhere): ?>
                    <?php $worker = array_values(array_filter($employees, static fn ($e): bool => (int) $e->person_id === (int) $job->assigned_to)); ?>
                    <?= $made_elsewhere ? esc($link->assigned_name ?: 'Nobody yet') : ($worker === [] ? 'Nobody yet' : esc($worker[0]->first_name . ' ' . $worker[0]->last_name)) ?>
                <?php else: ?>
                <?= form_open('printjobs/assign/' . $job->id, 'class="form-inline"') ?>
                    <select name="employee_id" class="form-control input-sm" style="width:70%;">
                        <?= view('printjobs/worker_options', ['workers' => $workers, 'selected' => (int) $job->assigned_to]) ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary">Assign</button>
                <?= form_close() ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Customer -->
        <?php if ($customer): ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Customer</strong></div>
            <div class="panel-body">
                <?= esc($customer->first_name . ' ' . $customer->last_name) ?>
                <?php if (!empty($customer->email)): ?><br><small class="text-muted"><?= esc($customer->email) ?></small><?php endif; ?>
                <?php if (!empty($customer->phone_number)): ?><br><small class="text-muted"><span style="color:#25d366;">&#128172;</span> <?= esc($customer->phone_number) ?></small><?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($job->client_phone)): ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Client Phone</strong> <span style="color:#25d366;">&#9742;</span></div>
            <div class="panel-body">
                <?= esc($job->client_phone) ?>
                <small class="text-muted">(WhatsApp updates active)</small>
            </div>
        </div>
        <?php endif; ?>

        <!-- Meta -->
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Details</strong></div>
            <table class="table table-condensed" style="margin-bottom:0;">
                <tr><th>Created</th><td><?= $job->created_at ? date('d M Y H:i', strtotime($job->created_at)) : '-' ?></td></tr>
                <tr><th>Updated</th><td><?= $job->updated_at ? date('d M Y H:i', strtotime($job->updated_at)) : '-' ?></td></tr>
                <?php if ($job->completed_at): ?>
                <tr><th>Completed</th><td><?= date('d M Y H:i', strtotime($job->completed_at)) ?></td></tr>
                <?php endif; ?>
                <tr><th>Source</th><td><?= esc($job->source ?: 'pos') ?></td></tr>
                <tr><th>Sent by</th><td><?= $sender ? esc($sender->first_name . ' ' . $sender->last_name) : '-' ?></td></tr>
                <tr><th>Accepted</th><td><?= $job->accepted_at ? date('d M Y H:i', strtotime($job->accepted_at)) : 'Not yet' ?></td></tr>
                <?php if ($job->deadline): ?>
                <tr><th>Needed by</th><td><strong><?= date('d M Y H:i', strtotime($job->deadline)) ?></strong></td></tr>
                <?php endif; ?>
                <?php if ($job->sale_id): ?>
                <tr><th>Sale</th><td><?= $is_print_operator ? 'POS ' . (int) $job->sale_id : '<a href="' . base_url('sales/receipt/' . $job->sale_id) . '">POS ' . (int) $job->sale_id . '</a>' ?></td></tr>
                <?php endif; ?>
                <?php if ($job->ticket_ref): ?>
                <tr><th>Ticket Ref</th><td><?= esc($job->ticket_ref) ?></td></tr>
                <?php endif; ?>
            </table>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Job history</strong></div>
            <?= view('printjobs/timeline', ['events' => $events, 'with_job' => false]) ?>
        </div>

        <!-- Actions -->
        <div class="text-center" style="margin-top:10px;">
            <?php if (! $is_terminal): ?>
                <button type="button" class="btn btn-xs btn-default move-job" data-id="<?= (int) $job->id ?>" data-from="<?= $job->status ?>" data-next="cancelled" data-ask="Cancel this job: why?">Cancel job</button>
            <?php endif; ?>
            <?php if (! $is_print_operator && $link === null): ?>
            <?= form_open('printjobs/delete/' . $job->id, 'style="display:inline;" onsubmit="return confirm(\'Delete this print job?\');"') ?>
                <button type="submit" class="btn btn-xs btn-danger">
                    <i class="glyphicon glyphicon-trash"></i> <?= lang('Common.delete') ?>
                </button>
            <?= form_close() ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
$(function () {
    // Browsers cannot hide options everywhere, so the ones that do not match are taken out.
    var $all = $('#usage_material option').clone();
    $('#material_filter').on('input', function () {
        var term = this.value.trim().toLowerCase(), kept = $('#usage_material').val();
        var $found = $all.filter(function () { return !this.value || this.text.toLowerCase().indexOf(term) >= 0; }).clone();
        $('#usage_material').empty().append($found);
        if (term && $found.length === 2) { kept = $found[1].value; }
        $('#usage_material').val($found.filter(function () { return this.value === kept; }).length ? kept : '');
    }).on('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); } });
});
</script>
<?= view('printjobs/actions') ?>
<?= view('printjobs/ticket_script') ?>

<?= view('partial/footer') ?>
