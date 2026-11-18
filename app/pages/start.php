<?php
/** Setup guide: what to do, in order, to get an organisation working. Ticks itself as things are done. */
$title = 'Setup guide';
require_perm('settings.manage');
$a = get('a');
if (!$a && setting('setup_seen') !== '1') set_setting('setup_seen', '1', uid(), false);   // the first visit is the one a new organisation's administrator is sent to

if ($a === 'done') post_action(function () {
    $k = (string)post('key');
    must(preg_match('/^[a-z]{3,12}$/', $k) === 1, 'Unknown step.');
    set_setting('setup_done_' . $k, post('undo') ? '0' : '1', uid());
    return [null, url('start')];
});
if ($a === 'dismiss') post_action(function () {
    set_setting('setup_hide_banner', post('show') ? '0' : '1', uid());
    return [null, post('back') === 'dashboard' ? url('dashboard') : url('start')];
});
if ($a === 'profile') post_action(function () {
    $p = (string)post('process');
    if (isset(Process::PRESETS[$p])) { Process::applyPreset($p); return ['Loan process set to: ' . Process::PRESETS[$p][0] . '. You can fine-tune it under Loan Process Roles.', url('start')]; }
    throw new AppError('Choose one of the starting points.');
});

$guide = System::setupGuide();
$total = 0; $done = 0;
foreach ($guide as $items) foreach ($items as $it) { $total++; if ($it[2]) $done++; }
$pct = $total ? (int)round($done / $total * 100) : 0;
set_setting('cache.setup_progress', $done . '|' . $total . '|' . time(), null, false);
page_head('Setup guide', '', 'Follow these steps once and your organisation is ready for real work. Each ticks by itself when it is done.');
echo '<div class="card"><div class="card-h"><h2>' . $done . ' of ' . $total . ' steps done</h2><b>' . $pct . '%</b></div><div class="prog"><i style="width:' . $pct . '%"></i></div>';
echo $pct === 100 ? '<p class="muted">Everything is in place. You can come back here any time.</p>' : '<p class="muted">You do not have to finish everything today: start with 1 to 4 and the people you add can begin working.</p>';
echo '<form method="post" action="' . e(url('start', ['a' => 'dismiss'])) . '">' . csrf_field() . (setting('setup_hide_banner') === '1' ? '<input type="hidden" name="show" value="1"><button class="btn sm">Show the reminder on the dashboard again</button>' : '<button class="btn sm">Hide the reminder on the dashboard</button>') . '</form>';
echo '</div>';

// a quick way to pick how loans move, for organisations that have not decided yet
echo '<div class="card"><h2>How do loans move through your organisation?</h2><p class="muted">Pick the nearest and change it later. Nobody can approve or release their own work whichever you choose.</p>';
echo '<div class="role-grid">';
foreach (Process::PRESETS as $k => [$label]) {
    $on = setting('process_profile') === $k;
    echo '<form method="post" action="' . e(url('start', ['a' => 'profile'])) . '" class="role-card" style="cursor:default">' . csrf_field() . '<input type="hidden" name="process" value="' . e($k) . '"><div class="rc-h"><b>' . e($label) . '</b>' . ($on ? '<span class="badge b-ok">in use</span>' : '') . '</div>'
        . '<p>' . ($k === 'two_role' ? 'A loan officer prepares the loan; a manager verifies, approves and releases the money. Best for small teams.' : 'Different people prepare, verify, approve, and pay out. Best when you have finance staff and cashiers.') . '</p>'
        . '<div class="rc-f"><button class="btn sm ' . ($on ? '' : 'primary') . '">' . ($on ? 'Apply again' : 'Use this') . '</button></div></form>';
}
echo '</div></div>';

foreach ($guide as $group => $items) {
    echo '<div class="card"><h2>' . e($group) . '</h2><div class="steps wide">';
    foreach ($items as [$key, $label, $ok, $hint, $link, $manual]) {
        echo '<div class="step' . ($ok ? ' done' : '') . '"><span class="step-ic">' . icon($ok ? 'check' : 'clipboard', 18) . '</span><div class="step-t"><b>' . e($label) . '</b><small>' . e($hint) . '</small></div>';
        echo '<div class="step-go"><a class="btn sm' . ($ok ? '' : ' primary') . '" href="' . e(url($link[0], $link[1])) . '">' . ($ok ? 'Open' : 'Do this') . '</a>';
        if ($manual) echo '<form method="post" action="' . e(url('start', ['a' => 'done'])) . '" style="display:inline">' . csrf_field() . '<input type="hidden" name="key" value="' . e($key) . '">' . ($ok ? '<input type="hidden" name="undo" value="1"><button class="btn sm" title="Mark as not done">Undo</button>' : '<button class="btn sm" title="I have done this">Mark done</button>') . '</form>';
        echo '</div></div>';
    }
    echo '</div></div>';
}
