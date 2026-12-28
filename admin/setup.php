<?php

$res = @include __DIR__.'/../../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../../main.inc.php';
if (!$res) exit;
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/ajax.lib.php';
require_once __DIR__.'/../class/projectworkflowconfig.class.php';
require_once __DIR__.'/../core/modules/modLmdbAdvancedPlanning.class.php';
if (!$user->admin || $user->socid || !isModEnabled('lmdbadvancedplanning')) accessforbidden();
$langs->loadLangs(array('admin', 'projects', 'lmdbadvancedplanning@lmdbadvancedplanning'));
$url = dol_buildpath('/lmdbadvancedplanning/admin/setup.php', 1);
require __DIR__.'/route_models.inc.php';
$module = new modLmdbAdvancedPlanning($db);
$values = LmdbProjectWorkflowConfig::values();
if (GETPOST('action', 'aZ09') === 'setwindow') {
	$token = GETPOST('token', 'alpha', 2);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)) accessforbidden();
	$days = GETPOST('days', 'alphanohtml', 2);
	if (!is_string($days) || !preg_match('/^[1-9][0-9]{0,2}$/D', $days)
		|| dolibarr_set_const($db, 'LMDBADVANCEDPLANNING_AUTOPROJECT_DELIVERY_WINDOW_WORKDAYS', $days, 'chaine', 0, '', (int) $conf->entity) <= 0) {
		setEventMessages($langs->trans('Error'), null, 'errors');
	} else {
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
	}
	header('Location: '.$url);
	exit;
}
if (GETPOST('action','aZ09') === 'setroutecap') {
	$token = GETPOST('token','alpha',2);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || !$token || !hash_equals((string) currentToken(),$token)) accessforbidden();
	$hours = GETPOST('caphour','alphanohtml',2);
	$minutes = GETPOST('capmin','alphanohtml',2);
	if (!is_string($hours) || !is_string($minutes) || !preg_match('/^[0-9]{0,2}$/D',$hours) || !preg_match('/^[0-9]{0,2}$/D',$minutes)
		|| (int) $minutes > 59 || ($cap = (int) $hours * 60 + (int) $minutes) < 1 || $cap > 1440
		|| dolibarr_set_const($db,'LMDBADVANCEDPLANNING_ROUTE_CAP',$cap,'chaine',0,'',(int) $conf->entity) <= 0) {
		setEventMessages($langs->trans('Error'),null,'errors');
	} else {
		setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
	}
	header('Location: '.$url);
	exit;
}
$tab = GETPOST('tab', 'alpha');
if (!in_array($tab, array('about', 'compatibility','depots'), true)) $tab = 'settings';
if ($tab === 'depots') require __DIR__.'/depots.inc.php';
llxHeader('', $module->name);
print load_fiche_titre($module->name, '<a href="'.DOL_URL_ROOT.'/admin/modules.php?search_keyword=lmdbadvancedplanning">'.$langs->trans('BackToModuleList').'</a>', 'project');
$head = array(array($url, $langs->trans('Settings'), 'settings'), array($url.'?tab=depots',$langs->trans('LmdbDepots'),'depots'), array($url.'?tab=compatibility', $langs->trans('Compatibility'), 'compatibility'), array($url.'?tab=about', $langs->trans('About'), 'about'));
print dol_get_fiche_head($head, $tab, $module->name, -1, 'project');
if ($tab === 'depots') {
	require __DIR__.'/depots.tpl.php';
} elseif ($tab === 'settings') {
	print load_fiche_titre($langs->trans('DocumentModules'),'','');
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('Name').'</td><td>'.$langs->trans('Description').'</td>';
	print '<td class="center width60">'.$langs->trans('Status').'</td><td class="center width60">'.$langs->trans('Default').'</td></tr>';
	print '<tr class="liste_titre"><td colspan="4">'.$langs->trans('LmdbRoutes').'</td></tr>';
	print '<tr class="oddeven"><td>tournee</td><td>'.$langs->trans('LmdbRoutePDF').'</td>';
	foreach (array('active'=>$active,'default'=>$default) as $key=>$enabled) {
		print '<td class="center">';
		if ($key === 'active' || $active) {
			$op = $key === 'active' ? ($enabled ? 'disablepdf' : 'activatepdf') : ($enabled ? 'unsetpdf' : 'defaultpdf');
			print '<form method="post" action="'.$url.'"><input type="hidden" name="token" value="'.newToken().'">';
			print '<button class="buttonlink" name="action" value="'.$op.'">'.img_picto($langs->trans($enabled ? 'Enabled' : 'Disabled'),$enabled ? 'switch_on' : 'switch_off').'</button></form>';
		}
		print '</td>';
	}
	print '</tr></table></div>';
	$form = new Form($db);
	print '<form method="post" action="'.$url.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="setroutecap">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('LmdbRoutes').'</th><th class="right">'.$langs->trans('Value').'</th></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans('LmdbCap').'</td><td class="right">';
	$form->select_duration('cap',getDolGlobalInt('LMDBADVANCEDPLANNING_ROUTE_CAP',468)*60,0,'text');
	print ' <button class="button">'.$langs->trans('Save').'</button></td></tr></table></form>';
	require_once __DIR__.'/../class/routewatch.class.php';
	$running = (new LmdbRouteWatch($db))->registered((int) $conf->entity) && LmdbRouteWatch::available();
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('LmdbWatchJob').'</th><th class="right">'.$langs->trans('Status').'</th></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans('LmdbWatchInfo').'</td><td class="right">'.$langs->trans($running?'Enabled':'Disabled').'</td></tr>';
	foreach (['HUB','MAIL'] as $channel) {
		print '<tr class="oddeven"><td>'.$langs->trans('LmdbWatch'.$channel).'</td><td class="right">';
		print ajax_constantonoff('LMDBADVANCEDPLANNING_WATCH_'.$channel,array(),(int) $conf->entity,0,0,1,2,0,1);
		print '</td></tr>';
	}
	print '</table>';
	print '<p>'.$langs->trans('LmdbInheritance').'</p><div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Projects').'</th><th class="right">'.$langs->trans('Value').'</th></tr>';
	foreach ($values as $key => $value) {
		$name = 'LMDBADVANCEDPLANNING_'.$key;
		print '<tr class="oddeven"><td>'.$langs->trans($name).'</td><td class="right">';
		if (LmdbProjectWorkflowConfig::legacyOwner() && getDolGlobalInt('JPSUN_'.(strpos($key, 'AUTOPROJECT_') === 0 ? 'AUTOPROJECT_ON_PROPAL_SIGNED' : $key))) {
			print 'JPSUN · '.((int) getDolGlobalInt('JPSUN_'.$key, LmdbProjectWorkflowConfig::OPTIONS[$key]));
		} elseif ($key === 'AUTOPROJECT_DELIVERY_WINDOW_WORKDAYS') {
			print '<form method="post" action="'.$url.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="setwindow">';
			print '<input type="number" min="1" max="999" name="days" value="'.$value.'" class="width50" required> <button class="button">'.$langs->trans('Save').'</button></form>';
		} else {
			print ajax_constantonoff($name, array(), (int) $conf->entity, 0, 0, 1, 2, 0, 1);
		}
		print '</td></tr>';
	}
	print '</table></div>';
} elseif ($tab === 'compatibility') {
	print 'Dolibarr '.dol_escape_htmltag(DOL_VERSION).' (20–25) · PHP '.PHP_VERSION.' (≥ '.implode('.', $module->phpmin).')';
	$available = LmdbProjectWorkflowConfig::massActions();
	print '<p>'.$langs->trans('LmdbBulkTasks').' '.dolGetBadge($langs->trans($available ? 'Enabled' : 'Disabled'), '', $available ? 'status4' : 'status0').' '.$langs->trans('LmdbBulkReason').'</p>';
} else {
	print dol_escape_htmltag($module->name.' '.$module->version).' · '.dol_escape_htmltag($module->description).' · '.dol_escape_htmltag(implode(', ', $module->depends));
}
print dol_get_fiche_end();
llxFooter();
$db->close();
