<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit;
if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || $user->socid || $user->id <= 0 || $conf->entity <= 0
	|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))
	|| (!$user->hasRight('projet','creer') && !$user->hasRight('projet','all','creer'))) accessforbidden();
require_once __DIR__.'/class/lmdbplanningroute.class.php';
require_once __DIR__.'/class/routeprojects.class.php';
require_once __DIR__.'/class/routesource.class.php';
require_once __DIR__.'/class/routeavailability.class.php';
require_once __DIR__.'/class/projectsite.class.php';
$langs->loadLangs(array('projects','lmdbadvancedplanning@lmdbadvancedplanning'));
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
$entity = (int) $conf->entity;
$form = new Form($db);
$list = dol_buildpath('/lmdbadvancedplanning/list.php', 1);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
	$token = GETPOST('token','alpha',2);
	if (!is_string($token) || !$token || !hash_equals((string) currentToken(),$token)) accessforbidden();
}
$when = $post ? GETPOSTDATE('rd') : dol_now();
$validDate = !$post || ($when && checkdate(GETPOSTINT('rdmonth'), GETPOSTINT('rdday'), GETPOSTINT('rdyear')));
if (!$validDate) {
	setEventMessages($langs->trans('ErrorBadDate'), null, 'errors');
	$when = dol_now();
}
$date = dol_print_date($when, '%Y-%m-%d');
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
require_once __DIR__.'/class/routedepots.class.php';
$depots = LmdbRouteDepots::choices($db,$entity,$mysoc);
$choice = $post ? GETPOST('depot','alphanohtml',2) : (string) array_key_first($depots);
$depot = is_string($choice) ? ($depots[$choice] ?? '') : '';
if ($depot === '') setEventMessages($langs->trans('LmdbInvalidDepot'),null,'errors');
$team = GETPOST('team','array:int',2) ?: array();
$selected = GETPOST('projects','array:int',2) ?: array();
$people = (new LmdbRouteAvailability($db,$user,$entity))->candidates();
$projects = LmdbRouteProjects::candidates($db,$user,$entity,$date);
$options = array();
$counts = array('LmdbIncomplete'=>0,'LmdbFullDay'=>0);
foreach ($projects as $id=>$p) {
	if ($p['reason']) {
		$counts[$p['reason']]++;
		continue;
	}
	$options[$id] = $p['label'].' · '.convertSecondToTime((int) ceil($p['seconds']), 'allhourmin').' · '.$langs->trans('LmdbTeamSize',$p['staff'])
		.($p['due'] ? ' · '.dol_print_date($db->jdate($p['due']),'day') : '');
}
if ($post && $validDate && GETPOST('createDraft','alpha',2)) {
	try {
		$route = new LmdbPlanningRoute($db);
		if ($depot === '' || strlen($depot)>180 || !$route->validateField($route->fields,'label',$depot)
			|| count($selected)>32 || array_diff($selected,array_keys($options)) || array_diff($team,array_keys($people))) throw new InvalidArgumentException();
		$day = array('version'=>1,'entity'=>$entity,'timezone'=>date_default_timezone_get(),'date'=>$date,'mode'=>'balanced',
			'weights'=>array(40,40,20),'depot'=>$depot,'depotId'=>(int) $choice,'start'=>'08:00','end'=>'17:00','breaks'=>array(array('12:00','13:00')),
			'tolerance'=>0,'source'=>'manual','staff'=>array(),'jobs'=>array(),'matrix'=>array('D'=>array()),'alternatives'=>array());
		foreach (array_values(array_unique($team)) as $i=>$uid) {
			$day['staff'][] = array('id'=>'T'.$i,'user'=>(int) $uid,'name'=>$people[$uid],'free'=>array(array('08:00','17:00')),'busy'=>array());
		}
		foreach (array_values(array_unique($selected)) as $i=>$pid) {
			$p = $projects[$pid];
			$project = new Project($db);
			if ($project->fetch((int) $pid) <= 0 || (int) $project->entity !== $entity || $project->restrictedProjectArea($user,'read') <= 0) throw new RuntimeException('project');
			$place = '';
			if ($user->hasRight('societe','contact','lire') && $user->hasRight('societe','lire') && isModEnabled('societe')) {
				$source = LmdbProjectSite::read($project,$user,$entity)['source'];
				if ($source && ($source->address || $source->town)) $place = $source->getFullAddress(0, ', ');
			}
			$key = 'P'.$i;
			$day['matrix'][$key] = array();
			$day['jobs'][] = array('id'=>$key,'projectId'=>(int) $pid,'name'=>dol_trunc($p['label'],44),
				'place'=>$place ? dol_trunc(str_replace(array(chr(10),chr(13)), ' ', $place), 60) : null,'duration'=>(int) ceil($p['seconds']/60),'due'=>$p['due'],
				'status'=>$p['due'] && $p['due']>$date ? 'upcoming' : 'due','windows'=>array(array('08:00','17:00')),
				'services'=>array(array('name'=>$project->ref,'staff'=>$p['staff'],'weather'=>isModEnabled('lmdbweather') && $user->hasRight('lmdbweather','forecast','read') ? 'forecast' : 'unknown')));
		}
		new LmdbDailyRoute($day,$entity);
		$route->storeDraft($user,$entity,$day,$people,0);
		setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'?id='.(int) $route->id);
		exit;
	} catch (Throwable $e) {
		dol_syslog('LmdbPlanningRoute create '.get_class($e).' line '.$e->getLine(), LOG_ERR);
		setEventMessages($langs->trans('LmdbDraftError'),null,'errors');
	}
}
llxHeader('', $langs->trans('LmdbNewRoute'));
print load_fiche_titre($langs->trans('LmdbNewRoute'),'<a href="'.$list.'">'.$langs->trans('BackToList').'</a>','fa-route');
print '<form method="post" name="newroute" action="'.dol_buildpath('/lmdbadvancedplanning/route_new.php',1).'"><input type="hidden" name="token" value="'.newToken().'">';
print dol_get_fiche_head();
print '<table class="border centpercent"><tr><td class="titlefield fieldrequired">'.$langs->trans('Date').'</td><td>';
print $form->selectDate($when,'rd',0,0,0,'newroute').' <button class="button small" formnovalidate>'.$langs->trans('LmdbRefresh').'</button></td></tr>';
print '<tr><td class="fieldrequired"><label for="depot">'.$langs->trans('LmdbRoute_depot').'</label></td><td>'.Form::selectarray('depot',$depots,$choice,0,0,0,'required',0,0,0,'','minwidth300').'</td></tr>';
print '<tr><td>'.$langs->trans('LmdbRoute_team').'</td><td>'.Form::multiselectarray('team',$people,$team,0,0,'minwidth300',0,0,'',0,'',1).'</td></tr>';
print '<tr><td>'.$langs->trans('LmdbEligible').' ('.count($options).')</td><td>';
print Form::multiselectarray('projects',$options,array_intersect($selected,array_keys($options)),0,0,'minwidth300',0,0,'',0,'',1);
print '<div class="opacitymedium">'.$langs->trans('LmdbEligibility',$counts['LmdbFullDay'],$counts['LmdbIncomplete'],convertSecondToTime(getDolGlobalInt('LMDBADVANCEDPLANNING_ROUTE_CAP',468)*60,'allhourmin')).'</div></td></tr></table>';
print dol_get_fiche_end();
print '<div class="center"><button type="submit" class="button" value="yes" name="createDraft">'.$langs->trans('LmdbCreateDraft').'</button> <a class="button button-cancel" href="'.$list.'">'.$langs->trans('Cancel').'</a></div></form>';
llxFooter();
$db->close();
