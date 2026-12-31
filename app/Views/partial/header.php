<?php
/**
 * @var object $user_info
 * @var array $menu
 * @var CodeIgniter\HTTP\IncomingRequest $request
 * @var array $config
 */

use Config\Services;

$request = Services::request();
?>

<!doctype html>
<html lang="<?= current_language_code() ?>">

<head>
    <meta charset="utf-8">
    <base href="<?= base_url() ?>">
    <title><?= esc($config['company']) . ' | ' . lang('Common.powered_by') . ' OSPOS ' . esc(config('App')->application_version) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="shortcut icon" type="image/svg+xml" href="images/favicon.svg">
    <?php $theme = (empty($config['theme']) ? 'flatly' : esc($config['theme'])); ?>
    <link rel="stylesheet" href="resources/bootswatch/<?= "$theme" ?>/bootstrap.min.css">

    <?php if (ENVIRONMENT == 'development' || get_cookie('debug') == 'true' || $request->getGet('debug') == 'true') : ?>
        <!-- inject:debug:css -->
        <link rel="stylesheet" href="resources/css/jquery-ui-fe010342cb.css">
        <link rel="stylesheet" href="resources/css/bootstrap-dialog-1716ef6e7c.css">
        <link rel="stylesheet" href="resources/css/jasny-bootstrap-40bf85f3ed.css">
        <link rel="stylesheet" href="resources/css/bootstrap-datetimepicker-66374fba71.css">
        <link rel="stylesheet" href="resources/css/bootstrap-select-66d5473b84.css">
        <link rel="stylesheet" href="resources/css/bootstrap-table-ed9d1a3360.css">
        <link rel="stylesheet" href="resources/css/bootstrap-table-sticky-header-07d65e7533.css">
        <link rel="stylesheet" href="resources/css/daterangepicker-85523b7dfe.css">
        <link rel="stylesheet" href="resources/css/chartist-c19aedb81a.css">
        <link rel="stylesheet" href="resources/css/chartist-plugin-tooltip-2e0ec92e60.css">
        <link rel="stylesheet" href="resources/css/bootstrap-tagsinput-5a6d46a06c.css">
        <link rel="stylesheet" href="resources/css/bootstrap-toggle-e12db6c1f3.css">
        <link rel="stylesheet" href="resources/css/bootstrap-4875cf7b0d.autocomplete.css">
        <link rel="stylesheet" href="resources/css/invoice-a99a4dfac3.css">
        <link rel="stylesheet" href="resources/css/ospos_print-bf10c1438b.css">
        <link rel="stylesheet" href="resources/css/ospos-1e044145f3.css">
        <link rel="stylesheet" href="resources/css/popupbox-57d45cb822.css">
        <link rel="stylesheet" href="resources/css/receipt-732a87b671.css">
        <link rel="stylesheet" href="resources/css/register-e88ac141ce.css">
        <link rel="stylesheet" href="resources/css/reports-ace7faf688.css">
        <!-- endinject -->
        <!-- inject:debug:js -->
        <script src="resources/js/jquery-12e87d2f3a.js"></script>
        <script src="resources/js/jquery-4fa896f615.form.js"></script>
        <script src="resources/js/jquery-a0350e8820.validate.js"></script>
        <script src="resources/js/jquery-ui-cbc65ff85e.js"></script>
        <script src="resources/js/bootstrap-894d79839f.js"></script>
        <script src="resources/js/bootstrap-dialog-27123abb65.js"></script>
        <script src="resources/js/jasny-bootstrap-7c6d7b8adf.js"></script>
        <script src="resources/js/bootstrap-datetimepicker-25e39b7ef8.js"></script>
        <script src="resources/js/bootstrap-select-b01896a67b.js"></script>
        <script src="resources/js/bootstrap-table-bdb06552ea.js"></script>
        <script src="resources/js/bootstrap-table-export-6389dc2aa5.js"></script>
        <script src="resources/js/bootstrap-table-mobile-fc655b68ab.js"></script>
        <script src="resources/js/bootstrap-table-sticky-header-cb4d83d172.js"></script>
        <script src="resources/js/moment-ad3346f890.min.js"></script>
        <script src="resources/js/daterangepicker-048c56a690.js"></script>
        <script src="resources/js/es6-promise-855125e6f5.js"></script>
        <script src="resources/js/FileSaver-e73b1946e8.js"></script>
        <script src="resources/js/html2canvas-e1d3a8d7cd.js"></script>
        <script src="resources/js/jspdf-bbbebb610c.umd.js"></script>
        <script src="resources/js/purify-f464b6553e.js"></script>
        <script src="resources/js/jspdf-92d87e47e8.plugin.autotable.js"></script>
        <script src="resources/js/tableExport-3d506dfa61.min.js"></script>
        <script src="resources/js/chartist-8a7ecb4445.js"></script>
        <script src="resources/js/chartist-plugin-pointlabels-0a1ab6aa4e.js"></script>
        <script src="resources/js/chartist-plugin-tooltip-116cb48831.js"></script>
        <script src="resources/js/chartist-plugin-axistitle-80a1198058.js"></script>
        <script src="resources/js/chartist-plugin-barlabels-4165273742.js"></script>
        <script src="resources/js/bootstrap-notify-376bc6eb87.js"></script>
        <script src="resources/js/bootstrap-tagsinput-855a7c7670.js"></script>
        <script src="resources/js/bootstrap-toggle-1c7a19a049.js"></script>
        <script src="resources/js/clipboard-908af414ab.js"></script>
        <script src="resources/js/imgpreview-1db063409f.full.jquery.js"></script>
        <script src="resources/js/manage_tables-e5dae00ba1.js"></script>
        <script src="resources/js/nominatim-89be77a11a.autocomplete.js"></script>
        <!-- endinject -->
    <?php else : ?>
        <!--inject:prod:css -->
        <link rel="stylesheet" href="resources/opensourcepos-99915967d2.min.css">
        <!-- endinject -->

        <!-- Tweaks to the UI for a particular theme should drop here  -->
        <?php if ($config['theme'] != 'flatly' && file_exists($_SERVER['DOCUMENT_ROOT'] . '/public/css/' . esc($config['theme']) . '.css')) { ?>
            <link rel="stylesheet" href="<?= 'css/' . esc($config['theme']) . '.css' ?>">
        <?php } ?>
        <!-- inject:prod:js -->
        <script src="resources/jquery-2c872dbe60.min.js"></script>
        <script src="resources/opensourcepos-33814dc21e.min.js"></script>
        <!-- endinject -->
    <?php endif; ?>

    <?= view('partial/header_js') ?>
    <?= view('partial/lang_lines') ?>

    <style>
        html {
            overflow: auto;
        }
    </style>
    <script src="<?= base_url('js/till_pc.js') . '?v=' . filemtime(FCPATH . 'js/till_pc.js') ?>"></script>
</head>

<body>
    <div class="wrapper">
        <div class="topbar">
            <div class="container">
                <div class="navbar-left" style="display:flex;align-items:center;gap:10px;">
                    <a href="javascript:void(0);" id="topbar-back-btn" onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href = '<?= base_url('home') ?>'; }" title="Go Back" style="color:#fff;text-decoration:none;font-size:12px;font-weight:600;padding:2px 8px;border:1px solid rgba(255,255,255,0.35);border-radius:4px;display:inline-flex;align-items:center;gap:4px;">
                        <span class="glyphicon glyphicon-arrow-left" style="font-size:11px;"></span> Back
                    </a>
                    <div id="liveclock"><?= date($config['dateformat'] . ' ' . $config['timeformat']) ?></div>
                </div>

                <div class="navbar-right" style="margin: 0;">
                    <button type="button" id="alert-sound-blocked" class="btn btn-warning btn-xs" style="display:none;margin-right:8px;">Click to turn on alert sounds</button>
                    <span id="notification-bell" style="position:relative;cursor:pointer;margin-right:8px;display:inline-block;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:middle;"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                        <span id="notification-badge" style="display:none;position:absolute;top:-6px;right:-8px;background:#e74c3c;color:#fff;font-size:10px;font-weight:700;border-radius:50%;min-width:16px;height:16px;text-align:center;line-height:16px;padding:0 4px;">0</span>
                    </span>
                    <div id="notification-dropdown" style="display:none;position:absolute;top:36px;right:10px;width:340px;max-height:400px;overflow-y:auto;background:#fff;border:1px solid #ddd;border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,0.15);z-index:9999;font-size:13px;">
                        <div style="padding:10px 12px;border-bottom:1px solid #eee;font-weight:600;display:flex;justify-content:space-between;align-items:center;">
                            <span>Notifications</span>
                            <a href="#" id="mark-all-read" style="font-size:11px;color:#3498db;text-decoration:none;">Mark all read</a>
                        </div>
                        <div id="notification-list"></div>
                        <div id="notification-empty" style="padding:20px;text-align:center;color:#999;">No new notifications</div>
                        <div style="padding:8px 12px;border-top:1px solid #eee;color:#333;font-size:12px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                            <label style="margin:0;font-weight:400;cursor:pointer;"><input type="checkbox" id="alert-sound-on" checked> Sound</label>
                            <button type="button" class="btn btn-default btn-xs" id="alert-sound-test">Test sound</button>
                            <button type="button" class="btn btn-default btn-xs" id="alert-desktop" style="display:none;">Also alert me in other windows</button>
                        </div>
                    </div>
                    <?= anchor("home/changePassword/$user_info->person_id", "$user_info->first_name $user_info->last_name", ['title' => 'Your profile and password']) ?>
                    <span>&nbsp;|&nbsp;</span>
                    <?= anchor('home/logout', lang('Login.logout')) ?>
                </div>

                <div class="navbar-center" style="text-align: center;">
                    <strong><?= esc($config['company']) ?></strong>
                </div>
            </div>
        </div>

        <!-- CENTER POPUP MODAL for new job notifications -->
        <div id="job-popup-overlay" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:99998;" onclick="return false;"></div>
        <div id="job-popup" style="display:none;position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,0.3);z-index:99999;width:420px;max-width:90vw;overflow:hidden;">
            <div id="job-popup-header" style="background:#3498db;color:#fff;padding:16px 20px;display:flex;align-items:center;gap:10px;">
                <span style="font-size:24px;">&#128196;</span>
                <div>
                    <div id="job-popup-title" style="font-weight:700;font-size:16px;">New Print Job</div>
                    <div id="job-popup-subtitle" style="font-size:12px;opacity:0.85;">A new job has been created</div>
                </div>
            </div>
            <div id="job-popup-body" style="padding:20px;">
                <div id="job-popup-message" style="font-size:14px;color:#333;margin-bottom:16px;"></div>
                <div id="job-popup-meta" style="font-size:12px;color:#666;margin-bottom:16px;"></div>
                <div style="display:flex;gap:8px;justify-content:flex-end;">
                    <button type="button" id="job-popup-assign-btn" class="btn btn-primary btn-sm" onclick="handleJobPopupAssign()">
                        <i class="glyphicon glyphicon-ok"></i> Accept job
                    </button>
                    <button type="button" id="job-popup-view-btn" class="btn btn-success btn-sm" onclick="handleJobPopupView()">
                        <i class="glyphicon glyphicon-eye-open"></i> View Job
                    </button>
                    <button type="button" class="btn btn-default btn-sm" id="job-popup-dismiss" onclick="closeJobPopup()">Dismiss</button>
                </div>
            </div>
        </div>

        <div class="navbar navbar-default" role="navigation">
            <div class="container">
                <div class="navbar-header">
                    <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target=".navbar-collapse">
                        <span class="sr-only">Toggle navigation</span>
                        <span class="icon-bar"></span>
                        <span class="icon-bar"></span>
                        <span class="icon-bar"></span>
                    </button>

                    <a class="navbar-brand hidden-sm" href="<?= base_url('dashboard') ?>">BeamLink POS</a>
                </div>

                <div class="navbar-collapse collapse">
                    <ul class="nav navbar-nav navbar-right">
                        <?php
                        $current_page = $request->getUri()->getSegment(1);
                        $current_sub  = $current_page . '/' . $request->getUri()->getSegment(2);
                        $has_sub_page = in_array($current_sub, array_merge(...array_column($menu ?? [], 'items')), true);
                        ?>
                        <?php foreach ($menu ?? [] as $group): ?>
                            <?php $is_open = in_array($has_sub_page ? $current_sub : $current_page, $group['items'], true); ?>
                            <?php if (count($group['items']) === 1): ?>
                                <li class="<?= $is_open ? 'active' : '' ?>">
                                    <a href="<?= base_url($group['items'][0]) ?>" class="menu-icon">
                                        <img src="<?= base_url("images/menubar/{$group['icon']}.svg") ?>" alt=""><br>
                                        <?= lang($group['label']) ?>
                                    </a>
                                </li>
                            <?php else: ?>
                                <li class="dropdown <?= $is_open ? 'active' : '' ?>">
                                    <a href="#" class="menu-icon dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">
                                        <img src="<?= base_url("images/menubar/{$group['icon']}.svg") ?>" alt=""><br>
                                        <?= lang($group['label']) ?> <span class="caret"></span>
                                    </a>
                                    <ul class="dropdown-menu">
                                        <?php foreach ($group['items'] as $page): ?>
                                            <li class="<?= $page === $current_page ? 'active' : '' ?>">
                                                <a href="<?= base_url($page) ?>"><img src="<?= base_url("images/menubar/{$page}.svg") ?>" alt=""> <?= lang("Module.{$page}") ?></a>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <div class="container">
            <div class="row">

    <script>
    (function() {
        var bell = document.getElementById('notification-bell');
        var dropdown = document.getElementById('notification-dropdown');
        var badge = document.getElementById('notification-badge');
        var list = document.getElementById('notification-list');
        var empty = document.getElementById('notification-empty');
        var markAllBtn = document.getElementById('mark-all-read');
        var isOpen = false;
        var base = <?= json_encode(rtrim(base_url(), '/'), JSON_HEX_TAG) ?>;
        // The newest notification this person was already alerted about.
        // Kept between pages so nothing is announced twice or missed.
        var seenKey = 'notif_seen_<?= (int) $user_info->person_id ?>';
        var popupQueue = [];
        var popupShowing = false;
        var answering = null;
        var answered = 0;
        var pageTitle = document.title;

        function open(n) {
            $.post(base + '/notifications/read/' + n.id).always(function() { window.location.href = base + '/' + String(n.link).replace(/^\/+/, ''); });
        }

        // Sounds. Browsers keep a page silent until somebody has clicked in it.
        var me = '<?= (int) $user_info->person_id ?>';
        var soundKey = 'alert_sound_off';
        var rungKey = 'notif_rung_' + me;
        var repeatKey = 'notif_repeat_' + me;
        var soundBox = document.getElementById('alert-sound-on');
        var blocked = document.getElementById('alert-sound-blocked');
        var desktopBtn = document.getElementById('alert-desktop');
        var audioCtx = null;
        try { audioCtx = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) {}

        function soundOn() { return localStorage.getItem(soundKey) !== '1'; }

        function showSoundState() {
            soundBox.checked = soundOn();
            blocked.style.display = audioCtx && audioCtx.state !== 'running' && soundOn() ? 'inline-block' : 'none';
        }

        function chime(notes) {
            var start = audioCtx.currentTime + 0.02;
            notes.forEach(function(note, i) {
                var osc = audioCtx.createOscillator();
                var gain = audioCtx.createGain();
                var at = start + i * 0.2;
                osc.connect(gain);
                gain.connect(audioCtx.destination);
                osc.type = 'triangle';
                osc.frequency.value = note;
                gain.gain.setValueAtTime(0.0001, at);
                gain.gain.exponentialRampToValueAtTime(0.6, at + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.3);
                osc.start(at);
                osc.stop(at + 0.32);
            });
        }

        // A job for this person sounds longer than an ordinary message.
        function playSound(forMe) {
            if (!audioCtx || !soundOn()) { return; }
            audioCtx.resume().then(function() { chime(forMe ? [660, 880, 1175, 660, 880, 1175] : [880, 1320]); }).catch(function() {});
            setTimeout(showSoundState, 300);
        }

        ['pointerdown', 'keydown'].forEach(function(type) {
            document.addEventListener(type, function() {
                if (audioCtx && audioCtx.state !== 'running') { audioCtx.resume().then(showSoundState).catch(function() {}); }
            }, true);
        });
        if (audioCtx) { audioCtx.onstatechange = showSoundState; }
        soundBox.addEventListener('change', function() {
            localStorage.setItem(soundKey, soundBox.checked ? '0' : '1');
            showSoundState();
        });
        document.getElementById('alert-sound-test').addEventListener('click', function() {
            localStorage.setItem(soundKey, '0');
            showSoundState();
            playSound(true);
        });
        blocked.addEventListener('click', function() { playSound(false); });

        if ('Notification' in window && Notification.permission === 'default') {
            desktopBtn.style.display = 'inline-block';
            desktopBtn.addEventListener('click', function() {
                Notification.requestPermission().then(function() { desktopBtn.style.display = 'none'; });
            });
        }

        function showOutside(n) {
            if (!('Notification' in window) || Notification.permission !== 'granted') { return; }
            try {
                var note = new Notification(n.title, {body: n.message || '', tag: 'beamlink-' + n.id});
                note.onclick = function() { window.focus(); note.close(); };
            } catch (e) {}
        }

        bell.addEventListener('click', function(e) {
            e.stopPropagation();
            isOpen = !isOpen;
            dropdown.style.display = isOpen ? 'block' : 'none';
            if (isOpen) loadNotifications();
        });

        document.addEventListener('click', function(e) {
            if (!dropdown.contains(e.target) && e.target !== bell) {
                dropdown.style.display = 'none';
                isOpen = false;
            }
        });

        if (markAllBtn) {
            markAllBtn.addEventListener('click', function(e) {
                e.preventDefault();
                $.post(base + '/notifications/read_all');
                var items = list.querySelectorAll('.notif-item');
                items.forEach(function(item) { item.style.background = '#fff'; });
                badge.style.display = 'none';
                badge.textContent = '0';
            });
        }

        function loadNotifications() {
            fetch(base + '/notifications', {headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    renderNotifications(data.notifications, data.unread_count);
                })
                .catch(function() {
                    // Retry with credentials
                    fetch(base + '/notifications', {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                        .then(function(r) { return r.json(); })
                        .then(function(data) { renderNotifications(data.notifications, data.unread_count); });
                });
        }

        function renderNotifications(notifications, count) {
            updateBadge(count);
            list.innerHTML = '';
            if (!notifications || notifications.length === 0) {
                empty.style.display = 'block';
                return;
            }
            empty.style.display = 'none';
            notifications.forEach(function(n) {
                var div = document.createElement('div');
                div.className = 'notif-item';
                div.style.cssText = 'padding:10px 12px;border-bottom:1px solid #f0f0f0;cursor:pointer;' + (n.is_read == 0 ? 'background:#eef6ff;' : '');
                var icon = n.type === 'job_new' ? '&#128196;' : n.type === 'job_status' ? '&#128260;' : n.type === 'job_assigned' ? '&#128101;' : '&#128276;';
                div.innerHTML = '<div style="display:flex;gap:8px;align-items:flex-start;">' +
                    '<span style="font-size:16px;">' + icon + '</span>' +
                    '<div style="flex:1;"><strong style="font-size:12px;">' + escHtml(n.title) + '</strong>' +
                    (n.message ? '<div style="font-size:11px;color:#666;margin-top:2px;">' + escHtml(n.message) + '</div>' : '') +
                    '<div style="font-size:10px;color:#999;margin-top:2px;">' + timeAgo(n.created_at) + '</div></div></div>';
                if (n.link) {
                    div.addEventListener('click', function() { open(n); });
                } else {
                    div.addEventListener('click', function() {
                        $.post(base + '/notifications/read/' + n.id);
                        div.style.background = '#fff';
                        updateBadge(Math.max(0, (parseInt(badge.textContent) || 1) - 1));
                    });
                }
                list.appendChild(div);
            });
        }

        function escHtml(s) {
            var d = document.createElement('div');
            d.appendChild(document.createTextNode(s || ''));
            return d.innerHTML;
        }

        function timeAgo(dt) {
            var diff = (Date.now() - new Date(dt).getTime()) / 1000;
            if (diff < 60) return 'just now';
            if (diff < 3600) return Math.floor(diff/60) + 'm ago';
            if (diff < 86400) return Math.floor(diff/3600) + 'h ago';
            return Math.floor(diff/86400) + 'd ago';
        }

        function showToast(title, message, n) {
            var toast = document.createElement('div');
            toast.style.cssText = 'position:fixed;top:60px;right:20px;z-index:99997;background:#fff;border-left:4px solid #3498db;border-radius:6px;box-shadow:0 4px 16px rgba(0,0,0,0.2);padding:14px 18px;max-width:360px;font-size:13px;animation:slideIn 0.3s ease;cursor:pointer;';
            toast.innerHTML = '<div style="font-weight:600;margin-bottom:3px;">' + escHtml(title) + '</div>' +
                '<div style="color:#555;">' + escHtml(message) + '</div>';
            toast.addEventListener('click', function() {
                if (n.link) open(n);
                toast.remove();
            });
            document.body.appendChild(toast);
            setTimeout(function() { if (toast.parentNode) toast.remove(); }, 8000);
        }

        function showJobPopup(n) {
            popupQueue.push(n);
            if (!popupShowing && !answering) processPopupQueue();
        }

        function processPopupQueue() {
            if (answering) { popupShowing = false; return; }
            if (popupQueue.length === 0) { popupShowing = false; window.beamlinkAlertOpen = false; return; }
            popupShowing = true;
            drawPopup(popupQueue.shift());
        }

        function drawPopup(n) {
            window.beamlinkAlertOpen = true;
            var overlay = document.getElementById('job-popup-overlay');
            var popup = document.getElementById('job-popup');
            var titleEl = document.getElementById('job-popup-title');
            var subtitleEl = document.getElementById('job-popup-subtitle');
            var msgEl = document.getElementById('job-popup-message');
            var metaEl = document.getElementById('job-popup-meta');
            var viewBtn = document.getElementById('job-popup-view-btn');
            var assignBtn = document.getElementById('job-popup-assign-btn');

            titleEl.textContent = n.title || 'New Notification';
            subtitleEl.textContent = n.type === 'job_new' ? 'A new print job needs attention' : 'This job was assigned to you';
            msgEl.textContent = n.message || '';
            metaEl.innerHTML = '<span style="color:#999;">' + timeAgo(n.created_at) + '</span>';

            if (n.link) {
                viewBtn.style.display = 'inline-block';
                viewBtn.onclick = function() { open(n); };
            } else {
                viewBtn.style.display = 'none';
            }

            document.getElementById('job-popup-header').style.background = n.type === 'job_assigned' ? '#d35400' : '#3498db';
            document.getElementById('job-popup-dismiss').textContent = n.type === 'job_assigned' ? 'Later' : 'Dismiss';

            var job = (n.type === 'job_new' || Number(n.can_accept) === 1) && /^\/printjobs\/view\/(\d+)$/.exec(n.link || '');
            assignBtn.style.display = job ? 'inline-block' : 'none';
            assignBtn.disabled = false;
            assignBtn.onclick = job ? function() {
                assignBtn.disabled = true;
                $.post({url: base + '/printjobs/accept/' + job[1], dataType: 'json'}).done(function(res) {
                    if (res.success) {
                        open(n);
                    } else {
                        assignBtn.style.display = 'none';
                        metaEl.textContent = res.message;
                    }
                }).fail(function() { assignBtn.disabled = false; });
            } : null;

            overlay.style.display = 'block';
            popup.style.display = 'block';
            popup.style.animation = 'popupBounceIn 0.4s ease';
        }

        window.closeJobPopup = function() {
            if (answering) {
                answered = answering.id;
                $.post(base + '/notifications/read/' + answering.id);
            }
            hidePopup();
        };

        function hidePopup() {
            document.getElementById('job-popup-overlay').style.display = 'none';
            document.getElementById('job-popup').style.display = 'none';
            answering = null;
            document.title = pageTitle;
            setTimeout(processPopupQueue, 200);
        }

        // A job given to this person stays on screen, on every page, until they
        // answer it or it is given to somebody else. It rings six times.
        function showAssigned(n) {
            if (!n || Number(n.id) === Number(answered)) {
                if (answering && !n) { hidePopup(); }
                return;
            }
            n.type = 'job_assigned';
            if (!answering || Number(answering.id) !== Number(n.id)) {
                answering = n;
                popupQueue = popupQueue.filter(function(other) { return other.link !== n.link; });
                drawPopup(n);
            }
            document.title = '(!) ' + n.title;

            var ring = {};
            try { ring = JSON.parse(localStorage.getItem(repeatKey)) || {}; } catch (e) {}
            if (Number(ring.id) !== Number(n.id)) { ring = {id: n.id, count: 0, at: 0}; }
            // Shared by every open tab, so only one of them rings.
            if (ring.count < 6 && Date.now() - ring.at >= 9000) {
                if (ring.count === 0 && document.hidden) { showOutside(n); }
                localStorage.setItem(repeatKey, JSON.stringify({id: n.id, count: ring.count + 1, at: Date.now()}));
                playSound(true);
            }
        }

        window.handleJobPopupView = function() {
            var viewBtn = document.getElementById('job-popup-view-btn');
            if (viewBtn.onclick) viewBtn.onclick();
        };

        window.handleJobPopupAssign = function() {
            var assignBtn = document.getElementById('job-popup-assign-btn');
            if (assignBtn.onclick) assignBtn.onclick();
        };

        function updateBadge(count) {
            if (count > 0) {
                badge.style.display = 'inline-block';
                badge.textContent = count > 99 ? '99+' : count;
            } else {
                badge.style.display = 'none';
            }
        }

        function pollNotifications() {
            fetch(base + '/notifications/unread_count', {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    updateBadge(data.count || 0);
                    var stored = localStorage.getItem(seenKey);
                    var latest = data.latest_id || 0;
                    showAssigned(data.assigned);
                    var isNew = stored !== null && latest > Number(stored);
                    var rings = isNew && latest > Number(localStorage.getItem(rungKey) || 0);
                    if (rings) { localStorage.setItem(rungKey, latest); }
                    // A tab nobody is looking at only rings; the message waits for the one they open.
                    if (!document.hidden || window.beamlinkPrint || stored === null) { localStorage.setItem(seenKey, latest); } else if (!rings) { return; }
                    if (!isNew) { return; }

                    return fetch(base + '/notifications', {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                        .then(function(r) { return r.json(); })
                        .then(function(nd) {
                            var fresh = (nd.notifications || []).filter(function(n) { return Number(n.id) > Number(stored) && n.is_read == 0; }).reverse();
                            // Jobs for this person have their own alert.
                            fresh = fresh.filter(function(n) { return n.type !== 'job_assigned'; });
                            if (fresh.length && rings) {
                                playSound(false);
                                if (document.hidden) { showOutside(fresh[0]); }
                            }
                            if (document.hidden && !window.beamlinkPrint) { return; }
                            fresh.forEach(function(n) {
                                if (n.type === 'job_new') {
                                    showJobPopup(n);
                                } else {
                                    showToast(n.title, n.message, n);
                                }
                            });
                            if (isOpen) loadNotifications();
                        });
                })
                .catch(function() {});
        }

        // Initial load + poll every 5 seconds
        pollNotifications();
        setInterval(pollNotifications, 5000);
        document.addEventListener('visibilitychange', function() { if (!document.hidden) { pollNotifications(); } });
        showSoundState();
    })();
    </script>
    <style>
    @keyframes slideIn { from { transform: translateX(100%); opacity:0; } to { transform: translateX(0); opacity:1; } }
    @keyframes popupBounceIn {
        0% { transform: translate(-50%,-50%) scale(0.7); opacity:0; }
        60% { transform: translate(-50%,-50%) scale(1.05); opacity:1; }
        100% { transform: translate(-50%,-50%) scale(1); opacity:1; }
    }
    .notif-item:hover { background: #f5f5f5 !important; }
    #job-popup-overlay { transition: opacity 0.2s; }
    #job-popup { transition: transform 0.2s; }
    </style>
