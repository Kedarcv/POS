<?php

use App\Models\Printjob;

/**
 * Print Jobs Dashboard — Kanban Board for Printing Team
 *
 * @var string $title
 * @var array  $board         Printjob::getBoard()
 * @var array  $day           Printjob::getDay()
 * @var array  $names         worker and client, by job
 * @var array  $low_stock
 */
$status_config = [
    'pending'    => ['label' => 'Pending', 'color' => '#94a3b8', 'icon' => 'glyphicon-time'],
    'designing'  => ['label' => 'Designing', 'color' => '#8b5cf6', 'icon' => 'glyphicon-pencil'],
    'proof_sent' => ['label' => 'Proof Sent', 'color' => '#3b82f6', 'icon' => 'glyphicon-send'],
    'approved'   => ['label' => 'Approved', 'color' => '#22c55e', 'icon' => 'glyphicon-ok-circle'],
    'printing'   => ['label' => 'Printing', 'color' => '#f59e0b', 'icon' => 'glyphicon-print'],
    'finishing'  => ['label' => 'Finishing', 'color' => '#f97316', 'icon' => 'glyphicon-scissors'],
    'qc'         => ['label' => 'QC', 'color' => '#06b6d4', 'icon' => 'glyphicon-search'],
    'ready'      => ['label' => 'Ready', 'color' => '#22c55e', 'icon' => 'glyphicon-ok-sign'],
    'collected'  => ['label' => 'Collected', 'color' => '#64748b', 'icon' => 'glyphicon-briefcase'],
];

$next_status = [
    'pending'    => 'designing',
    'designing'  => 'proof_sent',
    'proof_sent' => 'approved',
    'approved'   => 'printing',
    'printing'   => 'finishing',
    'finishing'  => 'qc',
    'qc'         => 'ready',
    'ready'      => 'collected',
];


?>

<?= view('partial/header') ?>

<style>
    .kanban-board { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 8px; min-height: 400px; }
    .kanban-column { min-width: 220px; max-width: 250px; flex: 1; background: #f8f9fa; border-radius: 6px; border: 1px solid #dee2e6; }
    .kanban-header { padding: 8px 10px; font-weight: 600; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px; border-radius: 5px 5px 0 0; color: #fff; display: flex; justify-content: space-between; align-items: center; }
    .kanban-header .badge { font-size: 0.85em; }
    .kanban-body { padding: 6px; min-height: 100px; max-height: calc(100vh - 170px); overflow-y: auto; }
    .kanban-card.just-moved { box-shadow: 0 0 0 3px #f59e0b; background: #fffbeb; }
    .kanban-card { background: #fff; border: 1px solid #dee2e6; border-radius: 4px; padding: 8px 10px; margin-bottom: 6px; cursor: pointer; transition: box-shadow 0.15s; font-size: 0.85em; border-left: 3px solid transparent; }
    .kanban-card:hover { box-shadow: 0 2px 8px rgba(0,0,0,0.12); }
    .kanban-card.whatsapp { border-left-color: #25d366; }
    .kanban-card.overdue { border-left-color: #dc3545; }
    .kanban-card .job-type { font-weight: 600; color: #333; }
    .kanban-card .job-meta { color: #6c757d; font-size: 0.8em; margin-top: 2px; }
    .kanban-card .job-client { color: #0d6efd; font-size: 0.8em; font-weight: 500; }
    .kanban-card .job-deadline { color: #dc3545; font-size: 0.75em; font-weight: 500; }
    .kanban-card .job-machine { color: #6f42c1; font-size: 0.75em; }
    .kanban-card .job-worker { margin: 4px 0 2px; }
    .kanban-card .job-worker .label { font-size: 0.9em; display: inline-block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; }
    .kanban-card .advance-btn { margin-top: 5px; }
    .earlier-heading { margin: 10px 0 6px; padding: 4px 6px; font-size: 0.75em; font-weight: 700; text-transform: uppercase; color: #b02a37; background: #fdecee; border-radius: 3px; }
    .stat-card { text-align: center; padding: 12px; border-radius: 6px; background: #fff; border: 1px solid #dee2e6; }
    .stat-card h3 { margin: 0; font-size: 1.8em; font-weight: 700; }
    .stat-card small { color: #6c757d; }
    .low-stock-alert { border-left: 3px solid #dc3545; }
    .search-box { max-width: 350px; }
</style>

<div class="row" style="margin-bottom: 12px;">
    <div class="col-xs-12">
        <div style="display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0;"><i class="glyphicon glyphicon-print"></i> <?= esc($title) ?></h3>
            <?php if (! $is_print_operator): ?>
            <div>
                <a href="<?= base_url('printjobs/myjobs') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-user"></i> My Jobs
                </a>
                <?php if ($sees_performance): ?>
                <a href="<?= base_url('printjobs/performance') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-stats"></i> Performance
                </a>
                <?php endif; ?>
                <a href="<?= base_url('printjobs/history') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-list-alt"></i> History
                </a>
                <a href="<?= base_url('printjobs/materials') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-folder-open"></i> <?= lang('Printjobs.materials') ?>
                </a>
                <a href="<?= base_url('machines') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-cog"></i> Machines
                </a>
                <a href="<?= base_url('printjobs/pricing') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-usd"></i> <?= lang('Printjobs.pricing') ?>
                </a>
                <a href="<?= base_url('printjobs/processes') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-tint"></i> <?= lang('Printjobs.processes') ?>
                </a>
                <a href="<?= base_url('printjobs/settings') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-cog"></i> <?= lang('Printjobs.settings') ?>
                </a>
                <?php if (\App\Libraries\BeamlinkSync::isConfigured()): ?>
                <a href="<?= base_url('printjobs/sync') ?>" class="btn btn-info btn-sm" title="Pull jobs from BeamLink ERP">
                    <i class="glyphicon glyphicon-refresh"></i> Sync from ERP
                </a>
                <?php endif; ?>
                <a href="<?= base_url('printjobs/new') ?>" class="btn btn-success btn-sm">
                    <i class="glyphicon glyphicon-plus"></i> <?= lang('Printjobs.new_job') ?>
                </a>
            </div>
            <?php else: ?>
            <a href="<?= base_url('printjobs/mine') ?>" class="btn btn-success"><i class="glyphicon glyphicon-plus"></i> <?= lang('Printjobs.new_job') ?></a>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (! $is_print_operator): ?><?= view('printjobs/team') ?><?php endif; ?>
<?= view('printjobs/incoming') ?>

<?= view('partial/flash') ?>
<!-- Search Bar -->
<div class="row" style="margin-bottom: 12px;">
    <div class="col-xs-12">
        <div class="input-group search-box">
            <input type="text" id="job_search" class="form-control input-sm" autocomplete="off" placeholder="<?= lang('Printjobs.search_placeholder') ?>">
            <span class="input-group-btn"><button type="button" class="btn btn-default btn-sm" id="job_search_clear" aria-label="Clear the search and show every job"><i class="glyphicon glyphicon-search"></i></button></span>
        </div>
        <p class="text-muted" id="job_search_none" style="margin:6px 0 0;" hidden>No job on the board matches. Older jobs are under <a href="<?= base_url('printjobs/history') ?>">History</a>.</p>
    </div>
</div>

<!-- How the day is going -->
<?php
$figures = [
    ['New today', $day['new'], ''],
    ['Backlog from earlier days', $day['backlog'], $day['backlog'] > 0 ? 'low-stock-alert' : ''],
    ['Finished today', $day['finished'], ''],
    ['Ready for collection', $day['ready'], ''],
    $is_print_operator ? ['Waiting to be accepted', count($incoming), ''] : ['Value of open jobs', to_currency($pipeline_value ?? 0), ''],
    ['Low stock items', count($low_stock), count($low_stock) > 0 ? 'low-stock-alert' : ''],
];
?>
<div class="row" id="job_stats" style="margin-bottom: 12px;">
    <?php foreach ($figures as [$label, $figure, $look]): ?>
    <div class="col-xs-6 col-sm-4 col-md-2" style="margin-bottom:8px;">
        <div class="stat-card <?= $look ?>">
            <h3 <?= $look !== '' ? 'style="color:#dc3545;"' : '' ?>><?= $figure ?></h3>
            <small><?= $label ?></small>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- Kanban Board -->
<div class="kanban-board" id="job_board">
    <?php foreach ($status_config as $st => $cfg): ?>
        <div class="kanban-column">
            <div class="kanban-header" style="background: <?= $cfg['color'] ?>;">
                <span><i class="glyphicon <?= $cfg['icon'] ?>"></i> <?= $cfg['label'] ?></span>
                <span>
                    <?php if ($board[$st]['earlier'] !== []): ?><span class="badge earlier-count" style="background:#dc3545;" title="From earlier days">+<?= count($board[$st]['earlier']) ?></span><?php endif; ?>
                    <span class="badge today-count" data-total="<?= count($board[$st]['today']) ?>" style="background: #fff; color: #333;" title="Today"><?= count($board[$st]['today']) ?></span>
                </span>
            </div>
            <div class="kanban-body" data-status="<?= $st ?>">
                <?php foreach ($board[$st] as $when => $jobs): ?>
                    <?php if ($when === 'earlier' && $jobs !== []): ?><div class="earlier-heading"><?= $st === 'ready' ? 'Not collected, earlier days' : 'Backlog, earlier days' ?> (<?= count($jobs) ?>)</div><?php endif; ?>
                    <?php foreach ($jobs as $job): ?>
                        <?php
                        $is_whatsapp = ($job->source ?? 'pos') === 'whatsapp';
                        $is_overdue  = ($job->deadline && strtotime($job->deadline) < time() && $st !== 'collected' && $st !== 'ready');
                        $card_class  = $is_overdue || $job->priority === 'urgent' ? 'overdue' : ($is_whatsapp ? 'whatsapp' : '');
                        $client_name = $names[(int) $job->id]['client'] ?? '';
                        $worker_name = $names[(int) $job->id]['worker'] ?? '';
                        ?>
                        <div class="kanban-card <?= $card_class ?>" data-id="<?= (int) $job->id ?>" data-href="<?= base_url('printjobs/view/' . $job->id) ?>" data-search="<?= esc(strtolower(implode(' ', [$job->job_number, $client_name, $worker_name, $job->client_phone, $job->notes, $job->material, $job->machine, \App\Models\Printjob::typeLabel($job->job_type)]))) ?>">
                            <div class="job-type">
                                <?= \App\Models\Printjob::typeLabel($job->job_type) ?>
                                <?php if ($is_whatsapp): ?>
                                    <span style="color: #25d366;" title="From WhatsApp"><i class="glyphicon glyphicon-comment"></i></span>
                                <?php endif; ?>
                            </div>
                            <div class="job-meta"><a href="<?= base_url('printjobs/view/' . $job->id) ?>"><?= esc($job->job_number) ?></a> &middot; Qty: <?= (int) $job->quantity ?>
                                <?php if ($job->priority === 'urgent'): ?><span class="label label-danger">Urgent</span><?php endif; ?> <?= view('printjobs/difficulty_badge', ['job' => $job]) ?></div>
                            <div class="job-worker"><span class="label label-<?= $worker_name !== '' ? 'info' : 'default' ?>"><i class="glyphicon glyphicon-wrench"></i> <?= $worker_name !== '' ? esc($worker_name) : 'Nobody yet' ?></span></div>
                            <?php if ($client_name): ?>
                                <div class="job-client"><i class="glyphicon glyphicon-user"></i> <?= esc($client_name) ?></div>
                            <?php endif; ?>
                            <?php if (! empty($job->client_phone)): ?>
                                <div class="job-meta" style="color:#25d366;font-size:11px;"><i class="glyphicon glyphicon-earphone"></i> <?= esc($job->client_phone) ?></div>
                            <?php endif; ?>
                            <?php if (! empty($job->machine)): ?>
                                <div class="job-machine"><i class="glyphicon glyphicon-cog"></i> <?= esc($job->machine) ?></div>
                            <?php endif; ?>
                            <?php if ($job->deadline): ?>
                                <div class="job-deadline <?= $is_overdue ? 'text-danger' : '' ?>">
                                    <i class="glyphicon glyphicon-time"></i> <?= date('d M H:i', strtotime($job->deadline)) ?>
                                    <?php if ($is_overdue): ?>
                                        <strong>OVERDUE</strong>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($job->total_cost > 0 && ! $is_print_operator): ?>
                                <div class="job-meta"><strong><?= to_currency($job->total_cost) ?></strong> <span class="label label-<?= \App\Models\Printjob::owed($job) > 0 ? 'warning' : 'success' ?>"><?= \App\Models\Printjob::owed($job) > 0 ? 'Not paid' : 'Paid' ?></span></div>
                            <?php elseif ((float) $job->total_cost <= 0 && ! $is_print_operator): ?>
                                <div class="job-meta"><span class="label label-warning">No price yet</span></div>
                            <?php endif; ?>
                            <?php if (! empty($job->notes)): ?>
                                <div class="job-meta" style="margin-top:2px; font-style:italic;"><?= esc(mb_strimwidth($job->notes, 0, 50, '...')) ?></div>
                            <?php endif; ?>
                            <?php if (isset($next_status[$st])): ?>
                                <div class="advance-btn">
                                    <?php if ($st === 'pending' && $job->accepted_at === null && (int) $job->assigned_to > 0 && (int) $job->assigned_to !== $person_id): ?>
                                        <small class="text-muted">Waiting for someone else to accept</small>
                                    <?php elseif ($st === 'pending' && $job->accepted_at === null): ?>
                                        <button type="button" class="btn btn-xs btn-block btn-success accept-job" data-id="<?= (int) $job->id ?>"><i class="glyphicon glyphicon-ok"></i> Accept job</button>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-xs btn-block btn-default move-job" data-id="<?= (int) $job->id ?>" data-from="<?= $st ?>" data-next="<?= $next_status[$st] ?>">
                                            <i class="glyphicon glyphicon-arrow-right"></i> <?= lang('Printjobs.' . $next_status[$st]) ?>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <?php if ($st === 'collected'): ?><p class="text-center"><a href="<?= base_url('printjobs/history') ?>">Earlier days are in History</a></p><?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<script type="text/javascript">
$(document).ready(function() {
    var board = document.getElementById('job_board'), key = 'beamlink_job_board', saved = null;

    function filter() {
        var words = $.trim($('#job_search').val()).toLowerCase().split(/\s+/), searching = words[0] !== '', found = 0;
        $(board).find('.kanban-column').each(function() {
            var shown = 0, $count = $(this).find('.today-count');
            $(this).find('.kanban-card').each(function() {
                var text = String($(this).attr('data-search') || '');
                var match = words.every(function(word) { return text.indexOf(word) !== -1; });
                $(this).toggle(match);
                shown += match ? 1 : 0;
            });
            found += shown;
            // While searching, one number for what was found and no headings.
            $(this).find('.earlier-count, .earlier-heading').toggle(!searching);
            $count.text(searching ? shown : $count.data('total'));
        });
        $('#job_search_none').prop('hidden', !searching || found > 0);
        $('#job_search_clear i').attr('class', 'glyphicon glyphicon-' + (searching ? 'remove' : 'search'));
    }
    // A finished search makes way for the whole board.
    function clearSearch() {
        $('#job_search').val('');
        filter();
    }
    $('#job_search').on('input', filter).on('keydown', function(e) {
        if (e.key === 'Escape') { clearSearch(); }
    });
    $('#job_search_clear').on('click', function() {
        clearSearch();
        $('#job_search').trigger('focus');
    });
    // Browsers put the old search back when somebody returns from a job.
    window.addEventListener('pageshow', clearSearch);

    $(board).on('click', '.kanban-card', function(e) {
        if (!$(e.target).closest('a, button').length) {
            window.location = $(this).data('href');
        }
    });

    // Where everybody was looking: the board sideways, each column, and the page.
    function place() {
        var columns = {};
        $(board).find('.kanban-body').each(function() { columns[$(this).data('status')] = this.scrollTop; });
        return {left: board.scrollLeft, columns: columns, page: window.pageYOffset};
    }
    function putBack(at) {
        board.scrollLeft = at.left;
        $(board).find('.kanban-body').each(function() { this.scrollTop = at.columns[$(this).data('status')] || 0; });
    }

    /* Show what changed without loading the page again, so nobody loses their place. */
    window.refreshJobs = function(moved) {
        return $.get(<?= json_encode(site_url('printjobs')) ?>).then(function(html) {
            var page = new DOMParser().parseFromString(html, 'text/html');
            if (!page.getElementById('job_board')) {
                window.location.reload();
                return;
            }
            var at = place(), top = board.getBoundingClientRect().top;
            ['print_team', 'incoming_jobs', 'job_stats', 'job_board'].forEach(function(id) {
                var now = document.getElementById(id), next = page.getElementById(id);
                if (now && next) {
                    now.className = next.className;
                    now.innerHTML = next.innerHTML;
                }
            });
            if (moved) { $('#job_search').val(''); }
            filter();
            putBack(at);
            window.scrollBy(0, board.getBoundingClientRect().top - top);
            if (moved) {
                var $card = $(board).find('.kanban-card[data-id="' + moved + '"]').addClass('just-moved');
                if ($card.length) {
                    var column = $card.closest('.kanban-body')[0];
                    column.scrollTop += $card[0].getBoundingClientRect().top - column.getBoundingClientRect().top - 10;
                }
                setTimeout(function() { $card.removeClass('just-moved'); }, 4000);
            }
        });
    };

    // Coming back from a job opens the board where it was left.
    window.addEventListener('pagehide', function() {
        try { sessionStorage.setItem(key, JSON.stringify(place())); } catch (e) { /* private window */ }
    });
    try { saved = JSON.parse(sessionStorage.getItem(key)); } catch (e) { /* nothing saved */ }
    if (saved) {
        putBack(saved);
        window.scrollTo(0, saved.page);
    }
});
</script>

<?= view('printjobs/actions') ?>
<?= view('partial/footer') ?>
