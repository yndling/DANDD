<?php
require __DIR__ . '/db.php';

$error = $_GET['error'] ?? '';
$success = $_GET['success'] ?? '';

$stmt = $conn->prepare('SELECT * FROM PLCdevices ORDER BY device_id DESC');
$stmt->execute();
$devices = db_fetch_all($stmt);

$stmt = $conn->prepare('SELECT rd.*, d.device_id, d.name AS device_name, d.switch_count
    FROM roomdeployment rd
    JOIN PLCdevices d ON d.IP_address = rd.ipaddress
    ORDER BY rd.room_id ASC');
$stmt->execute();
$rooms = db_fetch_all($stmt);

$stmt = $conn->prepare('SELECT pd.*, rd.roomnoname, rd.ipaddress AS room_plc_ip
    FROM PLCdeployment pd
    JOIN roomdeployment rd ON rd.room_id = pd.room_id
    ORDER BY pd.deployment_id ASC');
$stmt->execute();
$appliances = db_fetch_all($stmt);

$roomsByPlc = [];
foreach ($rooms as $r) {
    $roomsByPlc[$r['ipaddress']][] = $r;
}

$appsByRoom = [];
foreach ($appliances as $a) {
    $appsByRoom[$a['room_id']][] = $a;
}

$powerByPlc = [];
foreach ($devices as $d) {
    $powerByPlc[$d['IP_address']] = 0.0;
}
foreach ($appliances as $a) {
    $st = strtoupper(trim((string)($a['status'] ?? '')));
    if ($st === 'ON') {
        $powerByPlc[$a['room_plc_ip']] = ($powerByPlc[$a['room_plc_ip']] ?? 0) + (float)$a['power'];
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1f5635">
    <title>Power Systems Planner</title>
    <style>
        :root {
            --bg: #f5efe6;
            --panel: rgba(255, 251, 245, 0.96);
            --panel-strong: rgba(255, 250, 243, 0.98);
            --muted: #716254;
            --text: #1f1b16;
            --border: rgba(87, 113, 77, 0.18);
            --accent: #1f5635;
            --accent-2: #8c5f35;
            --accent-soft: rgba(31, 86, 53, 0.12);
            --accent-warm: rgba(140, 95, 53, 0.12);
            --shadow: 0 18px 40px rgba(31, 27, 22, 0.08);
            --shadow-soft: 0 10px 24px rgba(31, 27, 22, 0.06);
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: Inter, "Segoe UI", Arial, Helvetica, sans-serif;
            color: var(--text);
            background:
                radial-gradient(circle at top left, rgba(140, 95, 53, 0.12), transparent 24%),
                radial-gradient(circle at top right, rgba(31, 86, 53, 0.12), transparent 28%),
                linear-gradient(180deg, #fbf7ef 0%, #f0e3d2 100%);
            min-height: 100vh;
        }

        body.props-open { overflow-x: hidden; }

        .page-shell { width: min(1480px, calc(100% - 28px)); margin: 0 auto 28px; }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 18px 0 14px;
            position: sticky;
            top: 0;
            z-index: 30;
            background: linear-gradient(180deg, rgba(245, 239, 230, 0.96), rgba(245, 239, 230, 0.88));
            backdrop-filter: blur(10px);
        }

        .topbar h1 {
            margin: 0;
            font-size: clamp(1.35rem, 1.9vw, 1.8rem);
            letter-spacing: -0.03em;
        }

        .eyebrow {
            margin: 0 0 4px;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            font-weight: 800;
            color: var(--accent-2);
        }

        .topbar-copy {
            margin: 6px 0 0;
            color: var(--muted);
            max-width: 880px;
            line-height: 1.5;
        }

        .topbar-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            justify-content: flex-end;
        }

        .pill, .iconbtn, .cta-link {
            text-decoration: none;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: rgba(255, 250, 243, 0.96);
            color: var(--text);
            font-weight: 800;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease, background .18s ease;
        }

        .pill {
            padding: 10px 14px;
            font-size: 0.88rem;
        }

        .pill.primary, .cta-link {
            background: linear-gradient(180deg, #2d7044, #1f5635);
            color: #fff;
            border-color: rgba(31, 86, 53, 0.4);
        }

        .pill:hover, .iconbtn:hover, .cta-link:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-soft);
            border-color: rgba(31, 86, 53, 0.26);
        }

        .layout {
            display: grid;
            grid-template-columns: 104px minmax(0, 1fr);
            gap: 18px;
            align-items: start;
        }

        .panel {
            background: linear-gradient(180deg, rgba(255, 251, 245, 0.98), rgba(247, 240, 229, 0.98));
            border: 1px solid var(--border);
            border-radius: 22px;
            padding: 16px;
            box-shadow: var(--shadow);
        }

        .small { font-size: 0.86rem; color: var(--muted); }
        .alert {
            margin-bottom: 14px;
            padding: 12px 14px;
            border-radius: 14px;
            border: 1px solid var(--border);
            background: rgba(255, 250, 243, 0.95);
        }

        .alert.bad { border-color: rgba(140, 95, 53, 0.28); color: #7a4f2a; background: rgba(241, 226, 205, 0.9); }
        .alert.ok { border-color: rgba(31, 86, 53, 0.28); color: #1f5635; background: rgba(220, 236, 224, 0.95); }

        .dashboard-meta {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }

        .metric-card {
            padding: 14px;
            border-radius: 18px;
            border: 1px solid var(--border);
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.98), rgba(248, 240, 229, 0.94));
            box-shadow: var(--shadow-soft);
        }

        .metric-card .label {
            display: block;
            font-size: 0.75rem;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--muted);
        }

        .metric-card .value {
            display: block;
            margin-top: 8px;
            font-size: 1.65rem;
            font-weight: 900;
            letter-spacing: -0.05em;
        }

        .metric-card .note {
            display: block;
            margin-top: 4px;
            font-size: 0.84rem;
            color: var(--muted);
        }

        .section-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 0 0 12px;
        }

        .section-title h2 {
            margin: 0;
            font-size: 1rem;
            letter-spacing: -0.02em;
        }

        .section-title p {
            margin: 4px 0 0;
            color: var(--muted);
        }

        .toolbar {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }

        .palette {
            display: flex;
            gap: 12px;
            align-items: stretch;
            flex-wrap: wrap;
        }

        .pal-wrap {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 6px;
            min-width: 74px;
        }

        .pal-item {
            width: 64px;
            height: 64px;
            border-radius: 18px;
            border: 1px solid var(--border);
            background: linear-gradient(180deg, rgba(255,255,255,.98), rgba(233, 216, 189, 0.85));
            display: grid;
            place-items: center;
            cursor: grab;
            user-select: none;
            transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease, background .18s ease;
            color: var(--accent-2);
            box-shadow: var(--shadow-soft);
        }

        .pal-item:hover {
            transform: translateY(-1px);
            border-color: rgba(31, 86, 53, 0.35);
            background: linear-gradient(180deg, rgba(229, 242, 230, 0.9), rgba(234, 227, 215, 0.95));
        }

        .pal-label {
            font-size: 0.74rem;
            font-weight: 900;
            letter-spacing: 0.05em;
            color: var(--accent-2);
        }

        .icon { width: 22px; height: 22px; }

        .rack {
            position: sticky;
            top: 90px;
            display: flex;
            flex-direction: column;
            gap: 10px;
            align-items: stretch;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: linear-gradient(180deg, rgba(255, 251, 245, 0.98), rgba(246, 238, 225, 0.98));
            box-shadow: var(--shadow);
        }

        .rack-title {
            font-size: 0.74rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: var(--muted);
            font-weight: 900;
            text-align: center;
            margin-bottom: 2px;
        }

        .plc-icon {
            width: 64px;
            height: 64px;
            margin: 0 auto;
            border-radius: 18px;
            border: 1px solid var(--border);
            background: linear-gradient(180deg, rgba(255,255,255,.98), rgba(240, 228, 208, 0.92));
            display: grid;
            place-items: center;
            cursor: pointer;
            user-select: none;
            transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
            color: var(--accent);
            box-shadow: var(--shadow-soft);
        }

        .plc-icon:hover {
            transform: translateY(-1px);
            border-color: rgba(31, 86, 53, 0.35);
            box-shadow: 0 8px 20px rgba(31, 86, 53, 0.12);
        }

        .chip { width: 28px; height: 28px; color: currentColor; }

        .canvas {
            position: relative;
            min-height: calc(100vh - 260px);
            border: 1px solid rgba(31, 86, 53, 0.16);
            border-radius: 24px;
            background:
                linear-gradient(180deg, rgba(255, 252, 246, 0.98), rgba(248, 241, 231, 0.96)),
                linear-gradient(90deg, rgba(31, 86, 53, 0.05) 1px, transparent 1px),
                linear-gradient(rgba(31, 86, 53, 0.05) 1px, transparent 1px);
            background-size: auto, 24px 24px, 24px 24px;
            overflow: hidden;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.8);
        }

        .canvas-lines { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; z-index: 1; }
        .canvas-empty {
            position: absolute;
            inset: 0;
            display: grid;
            place-items: center;
            text-align: center;
            color: var(--muted);
            padding: 20px;
        }

        .canvas-empty strong {
            display: block;
            font-size: 1.1rem;
            color: var(--text);
            margin-bottom: 6px;
        }

        .workspace { display: none; position: absolute; inset: 0; }
        .workspace.active { display: block; }

        .workspace-header {
            position: absolute;
            top: 12px;
            left: 12px;
            right: 12px;
            z-index: 2;
            display: flex;
            justify-content: space-between;
            gap: 12px;
            align-items: center;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 18px;
            background: rgba(255, 251, 245, 0.96);
            backdrop-filter: blur(8px);
            box-shadow: var(--shadow-soft);
        }

        .workspace-header strong { display: block; margin-bottom: 4px; }

        .item-icon {
            width: 36px;
            height: 36px;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: rgba(255, 250, 243, 0.94);
            display: grid;
            place-items: center;
            color: var(--accent-2);
            flex-shrink: 0;
        }

        .item-icon svg { width: 20px; height: 20px; }

        .room {
            position: absolute;
            width: 760px;
            height: 420px;
            border-radius: 20px;
            border: 1px solid rgba(31, 86, 53, 0.22);
            background: linear-gradient(180deg, rgba(255, 252, 246, 0.98), rgba(244, 235, 223, 0.96));
            box-shadow: 0 18px 44px rgba(31, 27, 22, 0.12);
            z-index: 3;
            overflow: hidden;
        }

        .room-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 14px;
            border-bottom: 1px solid var(--border);
            background: linear-gradient(90deg, rgba(31, 86, 53, 0.1), rgba(140, 95, 53, 0.08));
        }

        .room-head-left {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .room-title { font-weight: 900; }
        .room-sub { font-size: 0.82rem; color: var(--muted); }

        .room-handle, .appliance-handle {
            cursor: move;
            user-select: none;
            padding: 5px 10px;
            border-radius: 999px;
            border: 1px solid var(--border);
            background: rgba(255, 250, 243, 0.92);
            font-size: 0.75rem;
            color: var(--accent-2);
            font-weight: 800;
        }

        .room-body { position: relative; height: calc(100% - 56px); padding: 14px; overflow: hidden; }

        .appliance {
            position: absolute;
            width: 80px;
            height: 80px;
            border-radius: 18px;
            border: 1px solid var(--border);
            background: linear-gradient(180deg, rgba(255,255,255,.98), rgba(233, 216, 189, 0.88));
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 5;
            transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
            box-shadow: var(--shadow-soft);
        }

        .appliance:hover { transform: translateY(-1px); }
        .appliance::before { content: ''; position: absolute; inset: 6px; border-radius: 14px; pointer-events: none; opacity: 0; transition: opacity .2s ease; }
        .appliance::after {
            content: attr(data-status);
            position: absolute;
            left: 7px;
            top: 7px;
            padding: 2px 7px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.05em;
            line-height: 1;
            border: 1px solid transparent;
            pointer-events: none;
        }

        .appliance.on { border-color: rgba(31, 86, 53, 0.8); background: linear-gradient(180deg, rgba(232,250,232,.98), rgba(222, 237, 224, 0.85)); box-shadow: 0 0 0 1px rgba(31, 86, 53, 0.12), 0 10px 24px rgba(31, 86, 53, 0.18); animation: appliancePulse 1.7s ease-in-out infinite; }
        .appliance.on::before { opacity: 1; box-shadow: inset 0 0 0 1px rgba(31, 86, 53, 0.15), 0 0 24px rgba(31, 86, 53, 0.26); }
        .appliance.on::after { content: 'ON'; color: #174a27; background: rgba(223, 238, 225, 0.95); border-color: rgba(31, 86, 53, 0.28); }
        .appliance.on .item-icon { color: var(--accent); animation: applianceGlow 1.7s ease-in-out infinite; }
        .appliance.off { border-color: rgba(140, 95, 53, 0.32); background: linear-gradient(180deg, rgba(255, 250, 243, 0.96), rgba(235, 223, 203, 0.82)); opacity: .7; filter: saturate(.9); }
        .appliance.off::before { opacity: .4; box-shadow: inset 0 0 0 1px rgba(140, 95, 53, 0.12); }
        .appliance.off::after { content: 'OFF'; color: #7a4f2a; background: rgba(242, 228, 209, 0.95); border-color: rgba(140, 95, 53, 0.24); }
        .appliance.off .item-icon { color: #7a4f2a; }

        .appliance-main { width: 100%; display: flex; align-items: center; justify-content: center; }
        .delbtn {
            position: absolute;
            top: 7px;
            right: 7px;
            width: 24px;
            height: 24px;
            border-radius: 999px;
            border: 1px solid var(--border);
            background: rgba(255,250,243,.94);
            color: var(--accent-2);
            cursor: pointer;
            font-weight: 900;
            line-height: 22px;
            padding: 0;
            transition: all .2s ease;
        }
        .delbtn:hover { border-color: rgba(140, 95, 53, 0.55); color: #fff; background: var(--accent-2); }
        .selected { outline: 2px solid var(--accent); outline-offset: 2px; }

        .ctxmenu { position: fixed; z-index: 50; min-width: 130px; padding: 10px; border-radius: 16px; border: 1px solid var(--border); background: rgba(255,250,243,.98); box-shadow: 0 16px 40px rgba(31,27,22,.14); display: none; }
        .ctxmenu.open { display: block; }
        .ctxmenu .title { font-weight: 800; font-size: 0.82rem; color: var(--muted); margin-bottom: 8px; }
        .ctxmenu .rowbtn { display: flex; gap: 8px; }
        .ctxmenu button { flex: 1; padding: 8px 10px; border-radius: 12px; background: rgba(255,255,255,.85); border: 1px solid var(--border); color: var(--text); cursor: pointer; font-weight: 800; transition: all .2s ease; }
        .ctxmenu button.on { border-color: rgba(31, 86, 53, 0.5); color: #1f5635; background: rgba(223, 238, 225, 0.9); }
        .ctxmenu button.of { border-color: rgba(140, 95, 53, 0.45); color: #7a4f2a; background: rgba(242, 228, 209, 0.88); }

        .modal { position: fixed; inset: 0; display: none; place-items: center; background: rgba(31,27,22,.38); z-index: 60; padding: 18px; }
        .modal.open { display: grid; }
        .modal-box { width: min(980px, 100%); max-height: 90vh; overflow: auto; border-radius: 22px; border: 1px solid var(--border); background: linear-gradient(180deg, rgba(255,252,246,.98), rgba(248,240,229,.98)); box-shadow: 0 24px 80px rgba(31,27,22,.18); padding: 16px; }
        .sidebar { position: fixed; top: 14px; right: 14px; width: 380px; height: calc(100vh - 28px); overflow: auto; display: none; flex-direction: column; gap: 10px; z-index: 40; }
        .sidebar.open { display: flex; }
        .sidebar-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .sidebar-body { min-height: 220px; overflow: auto; }
        .sidebar .card { margin: 0; }
        .modal-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 10px; }
        .modal-title { font-weight: 900; font-size: 1.05rem; }
        .card { border: 1px solid var(--border); background: rgba(255,250,243,.88); border-radius: 18px; padding: 14px; box-shadow: var(--shadow-soft); }
        label { display: block; margin-top: 10px; font-size: 0.8rem; color: var(--muted); font-weight: 800; }
        input, select { width: 100%; margin-top: 6px; padding: 11px 12px; border-radius: 12px; border: 1px solid var(--border); background: rgba(255,255,255,.96); color: var(--text); font: inherit; }
        input:focus, select:focus { outline: 2px solid rgba(31, 86, 53, 0.16); border-color: rgba(31, 86, 53, 0.35); }
        form button { margin-top: 12px; }
        .row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .footer { margin-top: 10px; font-size: 0.82rem; color: var(--muted); }

        @keyframes appliancePulse { 0%,100% { transform: translateY(0); box-shadow: 0 0 0 1px rgba(31, 86, 53, 0.12), 0 10px 24px rgba(31, 86, 53, 0.16); } 50% { transform: translateY(-1px); box-shadow: 0 0 0 1px rgba(31, 86, 53, 0.18), 0 12px 30px rgba(31, 86, 53, 0.24); } }
        @keyframes applianceGlow { 0%,100% { filter: drop-shadow(0 0 0 rgba(31, 86, 53, 0)); } 50% { filter: drop-shadow(0 0 10px rgba(31, 86, 53, 0.28)); } }

        @media (prefers-reduced-motion: reduce) { .appliance.on, .appliance.on .item-icon { animation: none; } }

        @media (max-width: 1160px) {
            .layout { grid-template-columns: 88px minmax(0,1fr); }
            .dashboard-meta { grid-template-columns: repeat(2, minmax(0,1fr)); }
            .room { width: 680px; }
        }

        @media (max-width: 820px) {
            .page-shell { width: calc(100% - 16px); }
            .topbar { flex-direction: column; align-items: flex-start; }
            .topbar-actions { justify-content: flex-start; }
            .layout { grid-template-columns: 1fr; }
            .rack { position: static; flex-direction: row; overflow-x: auto; justify-content: flex-start; }
            .dashboard-meta { grid-template-columns: 1fr; }
            .row { grid-template-columns: 1fr; }
            .room { width: min(100%, 560px); height: 360px; }
        }
    </style>
</head>
<body>
<div class="page-shell">
    <div class="topbar">
        <div>
            <p class="eyebrow">Power systems planner</p>
            <h1>Device Management</h1>
            <p class="topbar-copy">Design, assign, and monitor PLC rooms and appliances with a clearer workspace, stronger visual hierarchy, and faster actions.</p>
        </div>
        <div class="topbar-actions">
            <a class="pill primary" href="erp.php">ERP Dashboard</a>
            <div class="pill" id="activePill">Active PLC: -</div>
        </div>
    </div>

    <div class="layout">
        <div class="rack" id="deviceRack">
            <div class="rack-title">PLC</div>
            <?php foreach ($devices as $d): ?>
                <div class="plc-icon draggable" draggable="true" data-type="plc" data-plc-ip="<?= htmlspecialchars($d['IP_address']) ?>" data-device-id="<?= (int)$d['device_id'] ?>" data-device-name="<?= htmlspecialchars($d['name']) ?>" data-fw="<?= htmlspecialchars($d['fw']) ?>" data-switch-count="<?= (int)$d['switch_count'] ?>" data-status="<?= htmlspecialchars($d['status']) ?>" title="<?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['IP_address']) ?>)">
                    <svg class="chip" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="5" y="5" width="14" height="14" rx="3" stroke="currentColor" stroke-width="2"/><path d="M8 9h8M8 12h8M8 15h5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </div>
            <?php endforeach; ?>
            <a class="plc-icon" id="rackPlus" href="#" style="text-decoration:none;display:grid;place-items:center;" title="Add PLC">
                <svg class="chip" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 8v8M8 12h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </a>
        </div>

        <div class="panel">
            <?php if ($error): ?><div class="alert bad"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="alert ok"><?= htmlspecialchars($success) ?></div><?php endif; ?>

            <div class="dashboard-meta">
                <div class="metric-card">
                    <span class="label">Connected PLCs</span>
                    <span class="value"><?= count($devices) ?></span>
                    <span class="note"><?= count($devices) === 0 ? 'Add your first PLC to begin.' : 'Ready for workspace planning.' ?></span>
                </div>
                <div class="metric-card">
                    <span class="label">Rooms</span>
                    <span class="value"><?= count($rooms) ?></span>
                    <span class="note"><?= count($rooms) === 0 ? 'Create rooms under a PLC.' : 'Room assignments are active.' ?></span>
                </div>
                <div class="metric-card">
                    <span class="label">Appliances</span>
                    <span class="value"><?= count($appliances) ?></span>
                    <span class="note">Drag assets into rooms to connect them visually.</span>
                </div>
                <div class="metric-card">
                    <span class="label">On power</span>
                    <span class="value"><?= number_format(array_sum($powerByPlc), 2) ?> W</span>
                    <span class="note">Live estimate from devices currently marked ON.</span>
                </div>
            </div>

            <div class="section-title">
                <div>
                    <h2>Workspace controls</h2>
                    <p>Select a PLC to open its room canvas, then drag rooms and appliances into place.</p>
                </div>
            </div>

            <div class="toolbar">
                <div class="palette">
                    <div class="pal-wrap"><div class="pal-item draggable" draggable="true" data-type="template" data-template="ROOM" title="Room"><svg class="icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 10l8-6 8 6v8a2 2 0 0 1-2 2h-4v-6H10v6H6a2 2 0 0 1-2-2v-8z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></div><div class="pal-label">ROOM</div></div>
                    <div class="pal-wrap"><div class="pal-item draggable" draggable="true" data-type="template" data-template="AIRCON" title="Aircon"><svg class="icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="4" y="5" width="16" height="10" rx="3" stroke="currentColor" stroke-width="2"/><path d="M7 19h10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M8 9h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></div><div class="pal-label">AIRCON</div></div>
                    <div class="pal-wrap"><div class="pal-item draggable" draggable="true" data-type="template" data-template="FAN" title="Fan"><svg class="icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 12m-2 0a2 2 0 1 0 4 0a2 2 0 1 0-4 0" stroke="currentColor" stroke-width="2"/><path d="M12 4c2.8 0 4 2.2 4 4s-1.2 3-4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M20 12c0 2.8-2.2 4-4 4s-3-1.2-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M12 20c-2.8 0-4-2.2-4-4s1.2-3 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M4 12c0-2.8 2.2-4 4-4s3 1.2 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></div><div class="pal-label">FAN</div></div>
                    <div class="pal-wrap"><div class="pal-item draggable" draggable="true" data-type="template" data-template="LIGHT" title="Light"><svg class="icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M9 18h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M10 22h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M8 10a4 4 0 1 1 8 0c0 1.9-.9 2.9-1.8 3.8l-.2.2h-4l-.2-.2C8.9 12.9 8 11.9 8 10z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></div><div class="pal-label">LIGHT</div></div>
                </div>
            </div>

            <div class="canvas" id="canvas" data-canvas="1">
                <svg class="canvas-lines" id="canvasLines"></svg>
                <div class="canvas-empty" id="canvasEmpty">
                    <div>
                        <strong>Select a PLC to open its workspace.</strong>
                        <div class="small">Then drag rooms into the PLC zone and appliances into each room to build your layout.</div>
                    </div>
                </div>
                <div id="workspaces" style="position:absolute;inset:0;">
                    <?php foreach ($devices as $d): ?>
                        <?php $plcRooms = $roomsByPlc[$d['IP_address']] ?? []; ?>
                        <div class="workspace plc-zone" data-workspace="1" data-plc-zone="1" data-plc-ip="<?= htmlspecialchars($d['IP_address']) ?>" data-switch-count="<?= (int)$d['switch_count'] ?>" data-room-count="<?= count($plcRooms) ?>">
                            <div class="workspace-header">
                                <div>
                                    <strong><?= htmlspecialchars($d['name']) ?></strong>
                                    <div class="small">IP: <?= htmlspecialchars($d['IP_address']) ?> · Switches: <?= (int)$d['switch_count'] ?> · On load: <?= number_format((float)($powerByPlc[$d['IP_address']] ?? 0), 2) ?> W</div>
                                </div>
                                <div class="pill">Rooms <?= count($plcRooms) ?> / <?= (int)$d['switch_count'] ?></div>
                            </div>

                            <?php foreach ($plcRooms as $r): ?>
                                <div class="room" data-room-id="<?= (int)$r['room_id'] ?>" data-type="room" data-room-name="<?= htmlspecialchars($r['roomnoname']) ?>" data-bldgno="<?= htmlspecialchars($r['bldgno']) ?>" data-room-plc-ip="<?= htmlspecialchars($r['ipaddress']) ?>" draggable="true" style="left:0px;top:0px;">
                                    <div class="room-header">
                                        <div class="room-head-left">
                                            <span class="room-handle" data-room-handle="1">MOVE</span>
                                            <div class="item-icon" data-anchor="room"><svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 10l8-6 8 6v8a2 2 0 0 1-2 2h-4v-6H10v6H6a2 2 0 0 1-2-2v-8z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></div>
                                            <div>
                                                <div class="room-title"><?= htmlspecialchars($r['roomnoname']) ?></div>
                                                <div class="room-sub">Room #<?= (int)$r['room_id'] ?> · Building <?= htmlspecialchars($r['bldgno']) ?></div>
                                            </div>
                                        </div>
                                        <?php $roomApps = $appsByRoom[$r['room_id']] ?? []; ?>
                                        <div class="pill">Apps: <?= count($roomApps) ?></div>
                                    </div>
                                    <div class="room-body" data-room-dropzone="1" data-room-id="<?= (int)$r['room_id'] ?>">
                                        <?php foreach ($roomApps as $a): ?>
                                            <div class="appliance draggable" draggable="true" data-type="appliance" data-deployment-id="<?= (int)$a['deployment_id'] ?>" data-appliance-name="<?= htmlspecialchars($a['appliance_name']) ?>" data-appliance-id="<?= (int)$a['appliance_id'] ?>" data-brand="<?= htmlspecialchars($a['brand'] ?? '-') ?>" data-ipaddress="<?= htmlspecialchars($a['ipaddress'] ?? '') ?>" data-power="<?= htmlspecialchars((string)$a['power']) ?>" data-hp="<?= htmlspecialchars((string)$a['hp']) ?>" data-current="<?= htmlspecialchars((string)$a['current']) ?>" data-status="<?= htmlspecialchars($a['status']) ?>" data-room-id="<?= (int)$a['room_id'] ?>" style="left:0px;top:0px;">
                                                <button class="delbtn" type="button" title="Delete" data-del="1" data-deployment-id="<?= (int)$a['deployment_id'] ?>">×</button>
                                                <div class="appliance-main">
                                                    <span class="appliance-handle" data-app-handle="1">MOVE</span>
                                                    <div class="item-icon" data-anchor="app">
                                                        <?php $k = strtoupper((string)$a['appliance_name']); ?>
                                                        <?php if ($k === 'LIGHT'): ?>
                                                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M9 18h6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M10 22h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M8 10a4 4 0 1 1 8 0c0 1.9-.9 2.9-1.8 3.8l-.2.2h-4l-.2-.2C8.9 12.9 8 11.9 8 10z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
                                                        <?php elseif ($k === 'FAN'): ?>
                                                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 12m-2 0a2 2 0 1 0 4 0a2 2 0 1 0-4 0" stroke="currentColor" stroke-width="2"/><path d="M12 4c2.8 0 4 2.2 4 4s-1.2 3-4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M20 12c0 2.8-2.2 4-4 4s-3-1.2-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M12 20c-2.8 0-4-2.2-4-4s1.2-3 4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M4 12c0-2.8 2.2-4 4-4s3 1.2 4 4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                                                        <?php else: ?>
                                                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><rect x="4" y="5" width="16" height="10" rx="3" stroke="currentColor" stroke-width="2"/><path d="M7 19h10" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M8 9h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal" id="createModal" aria-hidden="true">
    <div class="modal-box">
        <div class="modal-head"><div class="modal-title">Create / Add Records</div><button class="iconbtn" type="button" id="btnCloseModal">Close</button></div>
        <div class="card" id="add-forms">
            <div style="font-weight:800;margin-bottom:10px;">Add PLC Device</div>
            <form class="card" method="post" action="add_device.php" autocomplete="off">
                <label>Name</label><input name="name" required maxlength="50">
                <div class="row">
                    <div><label>IP Address</label><input name="IP_address" required maxlength="15" placeholder="192.168.1.10"></div>
                    <div><label>FW</label><input name="fw" required maxlength="20" placeholder="v1.0"></div>
                </div>
                <div class="row">
                    <div><label>Switch Count (1/2/4)</label><select name="switch_count" required><option value="1">1</option><option value="2">2</option><option value="4">4</option></select></div>
                    <div><label>Power (W)</label><input name="power" type="number" step="0.01" value="0"></div>
                </div>
                <div class="row">
                    <div><label>Status</label><select name="status" required><option value="ON">ON</option><option value="OF">OF</option></select></div>
                    <div style="display:flex;justify-content:end;align-items:end;"><button type="submit" class="iconbtn">Save Device</button></div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Appliance Modal (used when dropping an appliance template) -->
<div class="modal" id="addApplianceModal" aria-hidden="true">
    <div class="modal-box">
        <div class="modal-head"><div class="modal-title">Add Appliance</div><button class="iconbtn" type="button" id="btnCloseAddAppliance">Close</button></div>
        <div class="card">
            <form id="addApplianceForm" class="card" autocomplete="off">
                <input type="hidden" name="action" value="create_appliance_from_palette">
                <input type="hidden" name="room_id" value="">
                <input type="hidden" name="kind" value="">
                <label>Appliance Type</label>
                <input name="appliance_name" readonly>
                <div class="row">
                    <div><label>Appliance ID</label><input name="appliance_id" type="number" min="1" required></div>
                    <div><label>Brand</label><input name="brand" maxlength="50" value="-"></div>
                </div>
                <div class="row">
                    <div><label>IP Address (optional)</label><input name="ipaddress" maxlength="15" placeholder="192.168.1.20"></div>
                    <div><label>Status</label><select name="status" required><option value="ON">ON</option><option value="OF">OF</option></select></div>
                </div>
                <div class="row">
                    <div><label>Power (W)</label><input name="power" type="number" step="0.01" min="0" value="0"></div>
                    <div><label>HP</label><input name="hp" type="number" step="0.01" min="0" value="0"></div>
                </div>
                <div class="row">
                    <div><label>Current (A)</label><input name="current" type="number" step="0.01" min="0" value="0"></div>
                    <div style="display:flex;align-items:end;justify-content:end;"><button type="submit" class="iconbtn">Add Appliance</button></div>
                </div>
            </form>
        </div>
    </div>
</div>

<aside class="panel sidebar" id="propsSidebar" aria-label="Properties panel">
        <div class="sidebar-head">
            <div class="modal-title">Properties</div>
            <button class="iconbtn" type="button" id="btnCloseProps">Close</button>
        </div>
        <div class="sidebar-body">
            <div class="card" id="propsCard"><div class="small">No selection.</div></div>
        </div>
    </aside>

<div class="ctxmenu" id="appMenu" aria-hidden="true">
    <div class="title">Appliance</div>
    <div class="rowbtn">
        <button type="button" class="on" id="appMenuOn">ON</button>
        <button type="button" class="of" id="appMenuOf">OFF</button>
    </div>
</div>

<script>
function postForm(url, dataObj){const body=new URLSearchParams();for(const k in dataObj)body.append(k,dataObj[k]);return fetch(url,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body}).then(r=>r.json())}
let dragPayload=null;let activePlcIp=null;
function activeWorkspaceEl(){if(!activePlcIp)return null;return document.querySelector('[data-workspace="1"][data-plc-ip="'+CSS.escape(activePlcIp)+'"]')}

function roomPosKey(plcIp){return 'roomPos:'+String(plcIp||'')}
function loadRoomPos(plcIp){try{const raw=localStorage.getItem(roomPosKey(plcIp));return raw?JSON.parse(raw):{}}catch{return {}}}
function saveRoomPos(plcIp,roomId,x,y){const all=loadRoomPos(plcIp);all[String(roomId)]={x:Math.round(x),y:Math.round(y)};localStorage.setItem(roomPosKey(plcIp),JSON.stringify(all))}

function appPosKey(roomId){return 'appPos:'+String(roomId||'')}
function loadAppPos(roomId){try{const raw=localStorage.getItem(appPosKey(roomId));return raw?JSON.parse(raw):{}}catch{return {}}}
function saveAppPos(roomId,deploymentId,x,y){const all=loadAppPos(roomId);all[String(deploymentId)]={x:Math.round(x),y:Math.round(y)};localStorage.setItem(appPosKey(roomId),JSON.stringify(all))}

function applyRoomPositions(){if(!activePlcIp)return;const ws=activeWorkspaceEl();if(!ws)return;const pos=loadRoomPos(activePlcIp);let nextX=10,nextY=80;ws.querySelectorAll('.room[data-room-id]').forEach(room=>{const id=room.dataset.roomId;const p=pos[String(id)];if(p&&typeof p.x==='number'){room.style.left=p.x+'px';room.style.top=p.y+'px';}else{room.style.left=nextX+'px';room.style.top=nextY+'px';saveRoomPos(activePlcIp,id,nextX,nextY);nextY+=190;if(nextY>520){nextY=80;nextX+=390;}}});setTimeout(drawLines,0)}
function applyAppPositions(){const ws=activeWorkspaceEl();if(!ws)return;ws.querySelectorAll('.room-body[data-room-id]').forEach(body=>{const roomId=body.dataset.roomId;const pos=loadAppPos(roomId);let nextX=10,nextY=10;body.querySelectorAll('.appliance[data-deployment-id]').forEach(app=>{const id=app.dataset.deploymentId;const p=pos[String(id)];if(p&&typeof p.x==='number'){app.style.left=p.x+'px';app.style.top=p.y+'px';}else{app.style.left=nextX+'px';app.style.top=nextY+'px';saveAppPos(roomId,id,nextX,nextY);nextX+=90;if(nextX>600){nextX=10;nextY+=90;}}});});setTimeout(drawLines,0)}

function normalizeApplianceStatus(value){return String(value||'OF').trim().toUpperCase()==='ON'?'ON':'OFF'}
function applyApplianceVisualState(el){if(!el)return;const status=normalizeApplianceStatus(el.dataset.status);el.dataset.status=status;el.classList.toggle('on',status==='ON');el.classList.toggle('off',status!=='ON')}
function syncApplianceVisualStates(root){(root||document).querySelectorAll('.appliance[data-status]').forEach(applyApplianceVisualState)}

function clamp(v,min,max){return Math.max(min,Math.min(max,v))}

function bindRoomMove(){const ws=activeWorkspaceEl();if(!ws)return;let moving=null,start=null;function mm(e){if(!moving||!start)return;const rect=ws.getBoundingClientRect();const dx=e.clientX-start.mx,dy=e.clientY-start.my;const newX=start.x+dx,newY=start.y+dy;const maxX=Math.max(0,rect.width-moving.offsetWidth-10);const maxY=Math.max(0,rect.height-moving.offsetHeight-10);moving.style.left=clamp(newX,0,maxX)+'px';moving.style.top=clamp(newY,50,maxY)+'px';drawLines()}
function mu(){if(!moving)return;saveRoomPos(activePlcIp,moving.dataset.roomId,parseInt(moving.style.left||'0',10)||0,parseInt(moving.style.top||'0',10)||0);moving=null;start=null}
if(!ws.dataset.roomMoveBound){ws.addEventListener('pointermove',mm);window.addEventListener('pointerup',mu);ws.dataset.roomMoveBound='1'}
ws.querySelectorAll('[data-room-handle="1"]').forEach(h=>{if(h.dataset.bound)return;h.dataset.bound='1';h.addEventListener('pointerdown',e=>{const room=h.closest('.room');if(!room)return;moving=room;start={mx:e.clientX,my:e.clientY,x:parseInt(room.style.left||'0',10)||0,y:parseInt(room.style.top||'0',10)||0};e.preventDefault()})})}

function bindAppMove(){const ws=activeWorkspaceEl();if(!ws)return;let moving=null,start=null,host=null;function mm(e){if(!moving||!start||!host)return;const rect=host.getBoundingClientRect();const dx=e.clientX-start.mx,dy=e.clientY-start.my;const newX=start.x+dx,newY=start.y+dy;const maxX=Math.max(0,rect.width-20-moving.offsetWidth);const maxY=Math.max(0,rect.height-20-moving.offsetHeight);moving.style.left=clamp(newX,0,maxX)+'px';moving.style.top=clamp(newY,0,maxY)+'px';drawLines()}
function mu(){if(!moving||!host)return;saveAppPos(host.dataset.roomId,moving.dataset.deploymentId,parseInt(moving.style.left||'0',10)||0,parseInt(moving.style.top||'0',10)||0);moving=null;start=null;host=null}
if(!ws.dataset.appMoveBound){ws.addEventListener('pointermove',mm);window.addEventListener('pointerup',mu);ws.dataset.appMoveBound='1'}
ws.querySelectorAll('[data-app-handle="1"]').forEach(h=>{if(h.dataset.bound)return;h.dataset.bound='1';h.addEventListener('pointerdown',e=>{const app=h.closest('.appliance');const body=app?app.closest('.room-body'):null;if(!app||!body)return;moving=app;host=body;start={mx:e.clientX,my:e.clientY,x:parseInt(app.style.left||'0',10)||0,y:parseInt(app.style.top||'0',10)||0};e.preventDefault()})})}

function onDragStart(e){const el=e.currentTarget;dragPayload={type:el.dataset.type||'',plcIp:el.dataset.plcIp||'',roomId:el.dataset.roomId||'',deploymentId:el.dataset.deploymentId||'',template:el.dataset.template||''};e.dataTransfer.setData('text/plain',JSON.stringify(dragPayload));e.dataTransfer.effectAllowed='move'}
function allowDrop(e){e.preventDefault();e.dataTransfer.dropEffect='move'}
function getPayload(e){try{const raw=e.dataTransfer.getData('text/plain');return raw?JSON.parse(raw):dragPayload}catch{return dragPayload}}
function bindDraggables(){document.querySelectorAll('.draggable[draggable="true"]').forEach(el=>{el.removeEventListener('dragstart',onDragStart);el.addEventListener('dragstart',onDragStart)})}

function setActivePlc(ip){if(!ip)return;activePlcIp=ip;localStorage.setItem('activePlcIp',ip);applyWorkspaceVisibility();updateActivePill();applyRoomPositions();bindRoomMove();applyAppPositions();bindAppMove();bindDeletes();setTimeout(drawLines,0);pollApplianceIpStatus().catch(()=>{})}
function applyWorkspaceVisibility(){const empty=document.getElementById('canvasEmpty');const workspaces=document.querySelectorAll('[data-workspace="1"]');let any=false;workspaces.forEach(ws=>{if(activePlcIp&&ws.dataset.plcIp===activePlcIp){ws.classList.add('active');any=true}else ws.classList.remove('active')});if(empty)empty.style.display=any?'none':'grid'}
function updateActivePill(){const pill=document.getElementById('activePill');if(!pill)return;pill.textContent=activePlcIp?'Active PLC: '+activePlcIp:'Active PLC: -'}

function bindRackClicks(){document.querySelectorAll('#deviceRack [data-type="plc"]').forEach(el=>{el.addEventListener('click',()=>setActivePlc(el.dataset.plcIp))})}

function bindDropzones(){const canvas=document.getElementById('canvas');if(canvas){canvas.addEventListener('dragover',allowDrop);canvas.addEventListener('drop',e=>{e.preventDefault();const p=getPayload(e);if(p&&p.type==='plc'&&p.plcIp){setActivePlc(p.plcIp)}})}
    document.querySelectorAll('[data-plc-zone="1"]').forEach(ws=>{ws.addEventListener('dragover',allowDrop);ws.addEventListener('drop',async e=>{e.preventDefault();const p=getPayload(e);if(!p)return;const plcIp=ws.dataset.plcIp||'';
        if(p.type==='template'&&p.template==='ROOM'){const res=await postForm('save_dragdrop.php',{action:'create_room_from_palette',plc_ip:plcIp,room_name:'',bldgno:'B1'});if(!res.ok){alert(res.error||'Failed');return;}location.reload();return;}
        if(p.type==='room'&&p.roomId){const res=await postForm('save_dragdrop.php',{action:'assign_room_to_device',room_id:p.roomId,plc_ip:plcIp});if(!res.ok){alert(res.error||'Failed');return;}location.reload();return;}
    })})
    document.querySelectorAll('[data-room-dropzone="1"]').forEach(zone=>{zone.addEventListener('dragover',allowDrop);zone.addEventListener('drop',async e=>{e.preventDefault();const p=getPayload(e);if(!p)return;const roomId=zone.dataset.roomId||'';
        const rect=zone.getBoundingClientRect();const x=Math.max(0,e.clientX-rect.left-10);const y=Math.max(0,e.clientY-rect.top-10);
        if(p.type==='template'&&['AIRCON','FAN','LIGHT'].includes(p.template)){
            // Open add appliance modal for user to fill details before creating
            openAddApplianceModal(p.template, roomId, x, y);
            return;
        }
        if(p.type==='appliance'&&p.deploymentId){const res=await postForm('save_dragdrop.php',{action:'assign_appliance_to_room',deployment_id:p.deploymentId,room_id:roomId});if(!res.ok){alert(res.error||'Failed');return;}saveAppPos(roomId,p.deploymentId,x,y);location.reload();return;}
    })})
}

function drawLines(){const svg=document.getElementById('canvasLines');if(!svg)return;svg.innerHTML='';const ws=activeWorkspaceEl();if(!ws)return;const wsRect=ws.getBoundingClientRect();ws.querySelectorAll('.room[data-room-id]').forEach(room=>{const roomAnchor=room.querySelector('[data-anchor="room"]');if(!roomAnchor)return;const rA=roomAnchor.getBoundingClientRect();const x1=rA.left+rA.width/2-wsRect.left;const y1=rA.top+rA.height/2-wsRect.top;
    room.querySelectorAll('.appliance [data-anchor="app"]').forEach(appAnchor=>{const aA=appAnchor.getBoundingClientRect();const x2=aA.left+aA.width/2-wsRect.left;const y2=aA.top+aA.height/2-wsRect.top;const path=document.createElementNS('http://www.w3.org/2000/svg','path');const mx=(x1+x2)/2;path.setAttribute('d',`M ${x1} ${y1} C ${mx} ${y1}, ${mx} ${y2}, ${x2} ${y2}`);path.setAttribute('stroke','rgba(0,0,0,1)');path.setAttribute('stroke-width','3');path.setAttribute('fill','none');svg.appendChild(path)})})}

function openModal(){const m=document.getElementById('createModal');if(!m)return;m.classList.add('open');m.setAttribute('aria-hidden','false')}
function closeModal(){const m=document.getElementById('createModal');if(!m)return;m.classList.remove('open');m.setAttribute('aria-hidden','true')}
function openPropsModal(){const p=document.getElementById('propsSidebar');if(p)p.classList.add('open');document.body.classList.add('props-open')}
function closePropsModal(){const p=document.getElementById('propsSidebar');if(p)p.classList.remove('open');document.body.classList.remove('props-open');const card=document.getElementById('propsCard');if(card)card.innerHTML='<div class="small">No selection.</div>'}

function escapeHtml(s){return String(s).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#039;')}
function renderProps(html){const card=document.getElementById('propsCard');if(!card)return;card.innerHTML=html;openPropsModal()}

function buildApplianceEditForm(el){
    const did=el.dataset.deploymentId||'';
    const nm=el.dataset.applianceName||'';
    const aid=el.dataset.applianceId||'';
    const brand=el.dataset.brand||'';
    const power=el.dataset.power||'';
    const hp=el.dataset.hp||'';
    const cur=el.dataset.current||'';
    const st=(el.dataset.status||'ON').toUpperCase();
    const ip=el.dataset.ipaddress||'';

    return (
        '<div style="font-weight:800;margin-bottom:10px;">Appliance</div>'+
        '<div class="small" style="margin-bottom:10px;"><b>Deployment ID:</b> '+escapeHtml(did)+' | <b>Type:</b> '+escapeHtml(nm)+'</div>'+
        '<div id="propsMsg" class="small" style="margin-bottom:10px;color:var(--muted);"></div>'+
        '<form id="appEditForm" class="card" autocomplete="off">'+
            '<input type="hidden" name="deployment_id" value="'+escapeHtml(did)+'">'+
            '<div class="row">'+
                '<div><label>Appliance ID</label><input name="appliance_id" type="number" min="1" required value="'+escapeHtml(aid)+'"></div>'+
                '<div><label>Brand</label><input name="brand" maxlength="50" value="'+escapeHtml(brand)+'"></div>'+
            '</div>'+
            '<div class="row">'+
                '<div><label>IP Address (optional)</label><input name="ipaddress" maxlength="15" placeholder="192.168.1.20" value="'+escapeHtml(ip)+'"></div>'+
                '<div><label>Status</label><select name="status" required><option value="ON"'+(st==='ON'?' selected':'')+'>ON</option><option value="OF"'+(st==='OF'?' selected':'')+'>OFF</option></select></div>'+
            '</div>'+
            '<div class="row">'+
                '<div><label>Power (W)</label><input name="power" type="number" step="0.01" min="0" value="'+escapeHtml(power)+'"></div>'+
                '<div><label>HP</label><input name="hp" type="number" step="0.01" min="0" value="'+escapeHtml(hp)+'"></div>'+
            '</div>'+
            '<div class="row">'+
                '<div><label>Current (A)</label><input name="current" type="number" step="0.01" min="0" value="'+escapeHtml(cur)+'"></div>'+
                '<div style="display:flex;align-items:end;justify-content:end;"><button type="submit" class="iconbtn">Save</button></div>'+
            '</div>'+
        '</form>'
    );
}

function buildApplianceInfoView(el){
    const did=el.dataset.deploymentId||'';
    const nm=el.dataset.applianceName||'';
    const aid=el.dataset.applianceId||'';
    const brand=el.dataset.brand||'-';
    const power=el.dataset.power||'0';
    const hp=el.dataset.hp||'0';
    const cur=el.dataset.current||'0';
    const st=(el.dataset.status||'ON').toUpperCase();
    const ip=el.dataset.ipaddress||'';

    return (
        '<div style="font-weight:800;margin-bottom:10px;">Appliance</div>'+
        '<div class="small" style="margin-bottom:10px;"><b>Deployment ID:</b> '+escapeHtml(did)+' | <b>Type:</b> '+escapeHtml(nm)+'</div>'+
        '<div class="card">'+
        '<div class="small"><b>Appliance ID:</b> '+escapeHtml(aid)+'</div>'+ 
        '<div class="small"><b>Brand:</b> '+escapeHtml(brand)+'</div>'+ 
        '<div class="small"><b>IP Address:</b> '+escapeHtml(ip)+'</div>'+ 
        '<div class="small"><b>Status:</b> '+escapeHtml(st)+'</div>'+ 
        '<div class="small"><b>Power (W):</b> '+escapeHtml(power)+'</div>'+ 
        '<div class="small"><b>HP:</b> '+escapeHtml(hp)+'</div>'+ 
        '<div class="small"><b>Current (A):</b> '+escapeHtml(cur)+'</div>'+ 
        '<div style="margin-top:10px;display:flex;justify-content:flex-end;"><button class="iconbtn" id="btnEditAppliance">Edit</button></div>'+ 
        '</div>'
    );
}

function selectElement(el){if(!el)return;const type=el.dataset.type||'';if(type==='room'){
    const rid=el.dataset.roomId||'';const nm=el.dataset.roomName||'';const b=el.dataset.bldgno||'';const plc=el.dataset.roomPlcIp||'';
    renderProps('<div style="font-weight:800;margin-bottom:10px;">Room</div>'+
        '<div class="small"><b>Room ID:</b> '+escapeHtml(rid)+'</div>'+
        '<div class="small"><b>Name:</b> '+escapeHtml(nm)+'</div>'+
        '<div class="small"><b>Building:</b> '+escapeHtml(b)+'</div>'+
        '<div class="small"><b>PLC:</b> '+escapeHtml(plc)+'</div>');
    return;
}
if(type==='appliance'){
    // Show read-only info with Edit button
    renderProps(buildApplianceInfoView(el));

    // Wire Edit button to replace panel with editable form
    const editBtn = document.getElementById('btnEditAppliance');
    if(editBtn){
        editBtn.addEventListener('click', ()=>{
            renderProps(buildApplianceEditForm(el));
            const form=document.getElementById('appEditForm');
            const msg=document.getElementById('propsMsg');
            if(form){
                form.addEventListener('submit', async (e)=>{
                    e.preventDefault();
                    const fd=new FormData(form);
                    const payload={action:'update_appliance_details'};
                    fd.forEach((v,k)=>payload[k]=String(v));
                    const res=await postForm('save_dragdrop.php', payload);
                    if(!res.ok){
                        if(msg){msg.style.color='rgba(239,68,68,1)';msg.textContent=res.error||'Failed to save.';}
                        return;
                    }

                    el.dataset.applianceId=payload.appliance_id;
                    el.dataset.brand=(payload.brand||'-');
                    el.dataset.ipaddress=(payload.ipaddress||'');
                    el.dataset.power=payload.power||'0';
                    el.dataset.hp=payload.hp||'0';
                    el.dataset.current=payload.current||'0';
                    el.dataset.status=(payload.status||'ON');

                    if(msg){msg.style.color='rgba(34,197,94,1)';msg.textContent='Saved.';}
                });
            }
        });
    }
    return;
}}

function setSelected(el){document.querySelectorAll('.selected').forEach(x=>x.classList.remove('selected'));if(el)el.classList.add('selected')}

let appMenuTarget=null;
function closeAppMenu(){const m=document.getElementById('appMenu');if(!m)return;m.classList.remove('open');m.setAttribute('aria-hidden','true');appMenuTarget=null}
function openAppMenuFor(el){const m=document.getElementById('appMenu');if(!m||!el)return;appMenuTarget=el;const rect=el.getBoundingClientRect();const margin=10,menuW=140,menuH=70;const spaceRight=window.innerWidth-rect.right;const preferRight=spaceRight>=menuW+margin;const x=preferRight?(rect.right+margin):Math.max(10,rect.left-menuW-margin);const y=clamp(rect.top+rect.height/2-menuH/2,10,window.innerHeight-menuH-10);m.style.left=x+'px';m.style.top=y+'px';m.classList.add('open');m.setAttribute('aria-hidden','false')}
function bindAppMenu(){const onBtn=document.getElementById('appMenuOn');const ofBtn=document.getElementById('appMenuOf');const menu=document.getElementById('appMenu');if(!menu||!onBtn||!ofBtn)return;
    async function setStatus(status){
        if(!appMenuTarget)return;
        const did=appMenuTarget.dataset.deploymentId||'';
        if(!did)return;
        const res=await postForm('save_dragdrop.php',{action:'set_appliance_status',deployment_id:did,status});
        if(!res.ok){alert(res.error||'Failed');return;}
        const nextStatus=normalizeApplianceStatus(res.status||status);
        appMenuTarget.dataset.status=nextStatus;
        applyApplianceVisualState(appMenuTarget);
    }
  
    onBtn.addEventListener('click',e=>{e.preventDefault();setStatus('ON')})
    ofBtn.addEventListener('click',e=>{e.preventDefault();setStatus('OFF')});
    document.addEventListener('click',e=>{const t=e.target;if(!menu.classList.contains('open'))return;if(menu.contains(t))return;if(appMenuTarget&&appMenuTarget.contains(t))return;closeAppMenu()},true);
    window.addEventListener('keydown',e=>{if(e.key==='Escape')closeAppMenu()});
}
function switchz(ipaddress,s1x,s2x) {
z1x='?s1='+s1x+'&s2='+s2x+'&ip='+ipaddress;
url = 'switchappx.php'+z1x;
url2 = 'switchappx.php?s1='+s1x+'&s2='+s2x+'&ip='+ipaddress;
//alert(url2);
fetch(url2)
.then(response => response.text())
.then(data => console.log('Success:', data))
.catch((error) => console.error('Error:', error));
}


function bindDeletes(){const canvas=document.getElementById('canvas');if(!canvas)return;canvas.querySelectorAll('[data-del="1"]').forEach(btn=>{if(btn.dataset.bound)return;btn.dataset.bound='1';btn.addEventListener('click',async e=>{e.preventDefault();e.stopPropagation();const did=btn.dataset.deploymentId||'';if(!did)return;closeAppMenu();if(!confirm('Delete this appliance?'))return;const res=await postForm('save_dragdrop.php',{action:'delete_appliance',deployment_id:did});if(!res.ok){alert(res.error||'Failed');return;}location.reload()})})}

function bindSelection(){const canvas=document.getElementById('canvas');if(!canvas)return;canvas.querySelectorAll('[data-type="room"],[data-type="appliance"]').forEach(el=>{
    el.addEventListener('click',e=>{
        if ((el.dataset.type||'') === 'appliance') { e.stopPropagation(); }
        setSelected(el);
        if((el.dataset.type||'')==='appliance')openAppMenuFor(el)
    });
    el.addEventListener('dblclick',e=>{
        if ((el.dataset.type||'') === 'appliance') { e.stopPropagation(); }
        // Toggle sidebar: if same appliance is already selected and sidebar open, close it.
        const sidebar = document.getElementById('propsSidebar');
        const currentSelected = document.querySelector('.selected');
        const isSame = currentSelected === el;
        if(isSame && sidebar && sidebar.classList.contains('open')){
            setSelected(null);
            closePropsModal();
            return;
        }
        setSelected(el);
        closeAppMenu();
        selectElement(el);
    });
})}

function bindToolbar(){
    const showAdd=document.getElementById('btnShowAdd');if(showAdd)showAdd.addEventListener('click',()=>openModal());
    const plus=document.getElementById('rackPlus');if(plus)plus.addEventListener('click',e=>{e.preventDefault();openModal()});
    const close=document.getElementById('btnCloseModal');if(close)close.addEventListener('click',()=>closeModal());
    const closeProps=document.getElementById('btnCloseProps');if(closeProps)closeProps.addEventListener('click',()=>closePropsModal());
    const modal=document.getElementById('createModal');if(modal)modal.addEventListener('click',e=>{if(e.target===modal)closeModal()});
    window.addEventListener('keydown',e=>{if(e.key==='Escape'){closeModal();closePropsModal();closeAppMenu()}});
}

function initActivePlc(){const stored=localStorage.getItem('activePlcIp');activePlcIp=stored||null;if(activePlcIp&&!document.querySelector('[data-workspace="1"][data-plc-ip="'+CSS.escape(activePlcIp)+'"]')){activePlcIp=null;localStorage.removeItem('activePlcIp')}
    syncApplianceVisualStates();applyWorkspaceVisibility();updateActivePill();if(activePlcIp){applyRoomPositions();bindRoomMove();applyAppPositions();bindAppMove();bindDeletes();setTimeout(drawLines,0)}
}

function ipStateKey(ip){return 'ipState:'+String(ip||'')}
function ipStateNameKey(ip){return 'ipStateName:'+String(ip||'')}
function readIpState(ip){const raw=localStorage.getItem(ipStateKey(ip));return raw===null?null:raw}
function writeIpState(ip,st,name){localStorage.setItem(ipStateKey(ip),String(st));if(name!==undefined)localStorage.setItem(ipStateNameKey(ip),String(name||''))}

async function pollDeploymentStatuses(){
    const ws=activeWorkspaceEl();
    if(!ws||!activePlcIp)return;
    const res=await postForm('save_dragdrop.php',{action:'list_appliance_statuses',plc_ip:activePlcIp});
    if(!res||!res.ok||!res.statuses)return;
    ws.querySelectorAll('.appliance[data-deployment-id]').forEach(el=>{
        const id=String(el.dataset.deploymentId||'');
        const next=res.statuses[id];
        if(!next)return;
        const normalized=normalizeApplianceStatus(next);
        if(normalizeApplianceStatus(el.dataset.status)===normalized)return;
        el.dataset.status=normalized;
        applyApplianceVisualState(el);
    });
}

async function pollApplianceIpStatus(){
    const ws=activeWorkspaceEl();
    if(!ws)return;
    const apps=[...ws.querySelectorAll('.appliance[data-ipaddress]')]
        .map(el=>({el,ip:String(el.dataset.ipaddress||'').trim(),name:String(el.dataset.applianceName||'').trim()}))
        .filter(x=>x.ip!=='');
    if(apps.length===0)return;

    const ips=[...new Set(apps.map(x=>x.ip))];
    const res=await postForm('save_dragdrop.php',{action:'check_ip_status',ips_json:JSON.stringify(ips)});
    if(!res||!res.ok||!res.statuses)return;

    ips.forEach(ip=>{
        const now=(res.statuses[ip]===true)?'ON':'OF';
        const prev=readIpState(ip);
        if(prev===null){
            const any=apps.find(x=>x.ip===ip);
            writeIpState(ip,now,any?any.name:'');
            const nm=(any&&any.name)?any.name:(localStorage.getItem(ipStateNameKey(ip))||'Appliance');
            alert(nm+' ('+ip+') is '+(now==='ON'?'ON':'OFF'));
            return;
        }
        if(prev!==now){
            const any=apps.find(x=>x.ip===ip);
            const nm=(any&&any.name)?any.name:(localStorage.getItem(ipStateNameKey(ip))||'Appliance');
            writeIpState(ip,now,nm);
            alert(nm+' ('+ip+') is '+(now==='ON'?'ON':'OFF'));
        }

        apps.filter(x=>x.ip===ip).forEach(x=>{x.el.dataset.status=now;applyApplianceVisualState(x.el)})
    });
}

bindToolbar();
bindRackClicks();
bindDraggables();
bindDropzones();
bindAppMenu();
bindDeletes();
bindSelection();
initActivePlc();
setInterval(()=>{pollDeploymentStatuses().catch(()=>{});pollApplianceIpStatus().catch(()=>{});}, 3000);
window.addEventListener('resize',()=>drawLines());

// Add appliance modal helpers
function openAddApplianceModal(kind, roomId, x, y){
    const modal = document.getElementById('addApplianceModal');
    const form = document.getElementById('addApplianceForm');
    if(!modal||!form) return;
    form.querySelector('input[name="room_id"]').value = String(roomId);
    form.querySelector('input[name="kind"]').value = String(kind);
    form.querySelector('input[name="appliance_name"]').value = String(kind).toUpperCase();
    form.querySelector('input[name="appliance_id"]').value = '';
    form.querySelector('input[name="brand"]').value = '-';
    form.querySelector('input[name="ipaddress"]').value = '';
    form.querySelector('select[name="status"]').value = 'ON';
    form.querySelector('input[name="power"]').value = '0';
    form.querySelector('input[name="hp"]').value = '0';
    form.querySelector('input[name="current"]').value = '0';
    modal.classList.add('open'); modal.setAttribute('aria-hidden','false');

    const closeBtn = document.getElementById('btnCloseAddAppliance');
    if(closeBtn) closeBtn.onclick = ()=>{ modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); };

    form.onsubmit = async function(e){
        e.preventDefault();
        const fd = new FormData(form);
        const payload = {};
        fd.forEach((v,k)=>payload[k]=String(v));
        const res = await postForm('save_dragdrop.php', payload);
        if(!res.ok){ alert(res.error||'Failed to add appliance'); return; }
        try{ localStorage.setItem('lastSelectedAppliance',String(res.deployment_id)); localStorage.setItem('lastSelectedRoom',String(roomId)); }catch(e){}
        modal.classList.remove('open'); modal.setAttribute('aria-hidden','true');
        saveAppPos(roomId,res.deployment_id,x,y);
        location.reload();
    };
}
</script>
</body>
</html>
