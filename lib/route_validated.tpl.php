<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
$route = $values['confirmedRoute'];
$jobs = array_column($values['jobs'],null,'id');
$time = static fn(int $minutes): string => sprintf('%02d:%02d',intdiv($minutes,60),$minutes%60);
if ($view !== 'card') {
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	$rows = [];
	if ($view === 'team') {
		$title = 'team';
		foreach ($route['team'] as $name) $rows[] = $name;
		foreach ($values['breaks'] as $pause) $rows[] = $langs->trans('LmdbRoute_breaks').' · '.implode(' – ', $pause);
	} elseif ($view === 'roads') {
		$title = 'matrix';
		$from = $values['depot'];
		foreach ($route['stops'] as $stop) {
			$to = ($jobs[$stop['id']]['place'] ?? '') ?: $jobs[$stop['id']]['name'];
			$rows[] = $from.' → '.$to.' · '.((int) $stop['drive']).' min';
			$from = $to;
		}
		$rows[] = $from.' → '.$values['depot'].' · '.((int) $route['back']).' min';
	} else {
		$title = 'excluded';
		foreach ($route['excluded'] ?? [] as $code=>$reason) {
			$reasons = array_map(static fn($key)=>$langs->transnoentities('LmdbRoute_'.($key === 'weather' ? 'blocked' : $key)),explode(',',$reason));
			$rows[] = $jobs[$code]['name'].' · '.implode(' / ',$reasons);
		}
	}
	print '<tr class="liste_titre"><th>'.$langs->trans('LmdbRoute_'.$title).'</th></tr>';
	foreach ($rows as $text) print '<tr class="oddeven"><td>'.dol_escape_htmltag($text).'</td></tr>';
	if (!$rows) print '<tr class="oddeven"><td class="opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
	print '</table></div>';
	return;
}
print '<p>'.$langs->trans('LmdbRoute_team').' · '.dol_escape_htmltag(implode(', ',$route['team'])).' · '.$langs->trans('LmdbRoute_return').' '.$time($route['return']).'</p>';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre">';
foreach (['visit','travel','arrival','windowTitle','weather'] as $key) print '<th>'.$langs->trans('LmdbRoute_'.$key).'</th>';
print '</tr>';
foreach ($route['stops'] as $stop) {
	$job = $jobs[$stop['id']];
	print '<tr class="oddeven" id="visit-'.dol_escape_htmltag($stop['id']).'"><td>'.dol_escape_htmltag($job['name'].' · '.($job['place'] ?? '')).'</td>';
	print '<td>'.((int) $stop['drive']).' min</td><td>'.$time($stop['arrive']).'</td><td>'.$time($stop['begin']).' – '.$time($stop['time']).'</td><td>';
	foreach ($stop['weather'] as $entry) print dol_escape_htmltag($entry[0]).' · '.$langs->trans('LmdbRoute_'.$entry[1]).'<br>';
	print '</td></tr>';
}
print '</table></div>';
