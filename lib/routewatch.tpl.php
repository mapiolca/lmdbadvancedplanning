<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
$res = $db->query('SELECT revision,slot_code,service_index,starts_at,checked_at,severity,uncertain,urgent,last_event,event_at'
	.' FROM '.MAIN_DB_PREFIX.'lmdbplanning_watch WHERE entity='.$entity.' AND fk_route='.$id.' ORDER BY starts_at,service_index');
if (!$res) {
	print '<div class="warning">'.$langs->trans('Error').'</div>';
	return;
}
$rows = [];
while ($watchRow = $db->fetch_object($res)) $rows[] = $watchRow;
$active = $rows && (int) $rows[0]->revision === (int) $draft->revision;
if (!$rows && !$canForecast) return;
print '<div id="watchState">';
if (!$ready || !$scheduled) print '<div class="warning">'.$langs->trans('LmdbWatchOff').'</div>';
if ($rows && !$active) print '<div class="warning">'.$langs->trans('LmdbRoute_watchChanged').'</div>';
if ($active && $canForecast) {
	$jobs = array_column($values['jobs'],null,'id');
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('LmdbWatchJob').'</th><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('LmdbWatchLast').'</th></tr>';
	foreach ($rows as $item) {
		$job = $jobs[$item->slot_code];
		$service = $job['services'][$item->service_index];
		$level = (int) $item->severity;
		$label = $langs->trans(['LmdbRoute_safe','LmdbRoute_risk','LmdbRoute_blocked'][$level]);
		if ($item->uncertain) $label = ($level ? $label.' · ' : '').$langs->trans('LmdbRoute_unknownWeather');
		if (!$item->checked_at) $label = $langs->trans('LmdbWatchPending');
		if ($item->urgent) $label .= ' · '.$langs->trans('LmdbWatch48');
		if ((int) $item->starts_at <= dol_now()) $label = $langs->trans('LmdbWatchEnded');
		print '<tr class="oddeven"><td><a href="#visit-'.rawurlencode($item->slot_code).'">'.dol_escape_htmltag($job['name'].' · '.($service['name'] ?? $job['name'])).'</a> · '.dol_print_date((int) $item->starts_at,'dayhour').'</td>';
		print '<td>'.$label.($item->checked_at?' · '.dol_print_date((int) $item->checked_at,'dayhour'):'').'</td>';
		print '<td>'.($item->last_event?$langs->trans('LmdbWatch'.$item->last_event).' · '.dol_print_date((int) $item->event_at,'dayhour'):'—').'</td></tr>';
	}
	print '</table></div>';
}
print '</div>';
if ($config['write'] && ($ready || $rows)) {
	$stop = $active || !$ready;
	print '<form method="post" id="routeWatch" data-active="'.(int) $active.'" action="'.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'">';
	foreach (['id'=>$id,'revision'=>$draft->revision,'token'=>newToken(),'action'=>$stop?'stopwatch':'watchroute'] as $key=>$value) {
		print '<input type="hidden" name="'.$key.'" value="'.dol_escape_htmltag((string) $value).'">';
	}
	print '<button class="button small">'.$langs->trans($stop?'LmdbWatchStop':($rows?'LmdbRoute_resumeWatch':'LmdbWatchStart')).'</button>';
	if (!$stop) print ' <span class="opacitymedium">'.$langs->trans('LmdbWatchHint').'</span>';
	print '</form>';
}
