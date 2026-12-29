<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit('Dolibarr unavailable');

if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || (int) ($conf->entity ?? 0) <= 0 || (int) $user->id <= 0 || $user->socid
	|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) {
	accessforbidden();
}
require_once __DIR__.'/class/routesource.class.php';
require_once __DIR__.'/class/siteweather.class.php';
require_once __DIR__.'/class/routeavailability.class.php';
require_once __DIR__.'/class/routedemo.class.php';
$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
$entity = (int)$conf->entity;
$zone = date_default_timezone_get();
$availability = new LmdbRouteAvailability($db,$user,$entity);
$mode = $user->conf->LMDB_ROUTE_MODE ?? 'balanced';
$modes = array_merge(array_keys(LmdbDailyRoute::MODES),['custom']);
if (!in_array($mode,$modes,true)) $mode = 'balanced';
if (!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)) {
	header('Allow: GET, POST');
	http_response_code(405);
	exit;
}
$canRoute = ($user->hasRight('projet','creer') || $user->hasRight('projet','all','creer'))
	&& isModEnabled('lmdbzoning') && $user->hasRight('lmdbzoning','lmdbzoning','read')
	&& $user->hasRight('lmdbzoning','lmdbzoning','geocode')
	&& dol_include_once('/lmdbzoning/class/lmdbzoningtravelservice.class.php')
	&& method_exists('LmdbZoningTravelService','matrix') && method_exists('LmdbZoningCompatibility','isTravelAvailable')
	&& LmdbZoningCompatibility::isTravelAvailable();
$validationPost = $_SERVER['REQUEST_METHOD'] === 'POST' && GETPOST('action','aZ09',2) === 'confirm_validate';
$taskPost = $_SERVER['REQUEST_METHOD'] === 'POST' && GETPOST('action','aZ09',2) === 'addtask';
$fieldPost = $_SERVER['REQUEST_METHOD'] === 'POST' && GETPOST('action','aZ09',2) === 'setroutefield';
$watchPost = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array(GETPOST('action','aZ09',2),['watchroute','stopwatch'],true);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$validationPost && !$taskPost && !$fieldPost && !$watchPost) {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	$token = GETPOST('token','alpha',2);
	if (!is_string($token) || $token === '' || !hash_equals((string)currentToken(),$token)) accessforbidden();
	$response = ['token'=>newToken()];
	try {
		if (GETPOST('action','aZ09',2) === 'roadmatrix') {
			if (!$canRoute) accessforbidden();
			require_once __DIR__.'/class/lmdbplanningroute.class.php';
			$draft = new LmdbPlanningRoute($db);
			$saved = $draft->loadDraft(GETPOSTINT('id',2),$user,$entity,$availability->candidates());
			if ((int) $draft->status !== 0 || (int) $draft->revision !== GETPOSTINT('revision',2)) throw new RuntimeException('conflict');
			// Limit external calls to a single provider-sized batch per request.
			$batch = GETPOSTINT('batch',2);
			$batches = LmdbRouteMatrixV1::batches($saved['jobs']);
			if (!isset($batches[$batch])) throw new InvalidArgumentException('roadScope');
			$saved['jobs'] = array_column($batches[$batch], 'job');
			$points = LmdbRouteMatrixV1::locations($saved,new LmdbSiteWeather($db,$user,$entity));
			$roads = (new LmdbZoningTravelService($db))->matrix($points,$user,true);
			$response['roads'] = LmdbRouteMatrixV1::expand($batches[$batch], $roads['matrix']);
			$response['moreRoads'] = isset($batches[$batch + 1]);
			echo json_encode($response,JSON_THROW_ON_ERROR);
			$db->close();
			exit;
		}
		$raw = GETPOST('scenario','none',2);
		if (!is_string($raw) || strlen($raw)>131072) throw new InvalidArgumentException('size');
		$input = json_decode($raw,true,24,JSON_THROW_ON_ERROR);
		if (!is_array($input) || !is_array($input['jobs'] ?? null) || !is_array($input['staff'] ?? null)) throw new InvalidArgumentException('jobs');
		$day = (new LmdbManualRouteV1($input,$entity,$zone))->day();
		// Validate the full request before querying the user's authorised calendars.
		new LmdbDailyRoute($day,$entity);
		$allowed = $availability->candidates();
		$day['staff'] = $availability->apply($day['staff'],$day['date'],$allowed);
		$cacheId = $entity.'-'.((int)$user->id);
		$cache = $_SESSION['lmdb_route_matrix'][$cacheId] ?? [];
		$day = LmdbRouteMatrixV1::prepare($day,$cache,time());
		$order = $input['order'] ?? null;
		if ($order !== null && (!is_array($order) || array_values($order)!==$order)) throw new InvalidArgumentException('order');
		// Moving a candidate or editing a line does not request forecasts or solve a route.
		if (GETPOST('action','aZ09',2) === 'savedraft' && $order === null && GETPOSTINT('prepareOnly',2) === 1 && empty($input['future'])) {
			$response['prepared'] = true;
		} else {
			$siteWeather = new LmdbSiteWeather($db,$user,$entity);
			$forecasts = $siteWeather->prepare($day);
			$result = (new LmdbDailyRoute($day,$entity,6000,$forecasts))->solve($order);
			$future = $input['future'] ?? [];
			if (!is_array($future) || count($future)>6) throw new InvalidArgumentException('date');
			foreach ($future as $date=>$slot) {
				if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !is_array($slot)
					|| !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))
					|| !is_array($slot['staff'] ?? null) || count($slot['staff'])>80) throw new InvalidArgumentException('date');
				$future[$date]['staff'] = $availability->apply($slot['staff'],$date,$allowed);
			}
			$excluded = [];
			foreach ($result['routes'] ?: [$result['failure']] as $route) {
				$excluded += $route['excluded'];
			}
			$result['reports'] = LmdbRouteReportsV1::suggest($day,$future,array_keys($excluded),$siteWeather);
			foreach ($result['routes'] as &$route) {
				LmdbSiteWeather::attachForecasts($route,$day,$forecasts);
				$route['price'] = $route['amount'] === null ? null : price(price2num($route['amount'],'MT'),0,$langs,1,-1,-1,$conf->currency);
			}
			unset($route);
			if ($result['limited']) dol_syslog('LmdbDailyRoute bounded search attempts='.$result['attempts'],LOG_INFO);
			if ($day['mode'] !== $mode) {
				require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
				if (dol_set_user_param($db,$conf,$user,['LMDB_ROUTE_MODE'=>$day['mode']]) < 0) throw new RuntimeException('mode');
			}
			$_SESSION['lmdb_route_matrix'][$cacheId] = $cache;
			$response['validationKey'] = LmdbDailyRoute::validationKey($result['routes'][0] ?? [], $order !== null);
			$response['result'] = $result;
			$response['loaded'] = date('H:i:s',$cache['at']);
		}
		if (GETPOST('action','aZ09',2) === 'savedraft') {
			require_once __DIR__.'/class/lmdbplanningroute.class.php';
			$draft = new LmdbPlanningRoute($db);
			$draft->id = GETPOSTINT('id',2);
			if ($draft->id <= 0 || !is_array($input['alternatives'] ?? null)) throw new InvalidArgumentException('invalid');
			foreach ($input['alternatives'] as $slot) {
				if (!is_array($slot) || !is_string($slot['id'] ?? null)) throw new InvalidArgumentException('invalid');
			}
			unset($input['future']);
			$draft->storeDraft($user,$entity,(new LmdbManualRouteV1($input,$entity,$zone))->day(),$allowed,GETPOSTINT('revision',2));
			$response['revision'] = $draft->revision;
			$response['heading'] = $draft->label.' · '.dol_print_date($draft->route_date,'day');
		}
	} catch (InvalidArgumentException $e) {
		$response['error'] = $e->getMessage();
	} catch (Throwable $e) {
		dol_syslog('LmdbDailyRoute simulation '.get_class($e).' line '.$e->getLine(),LOG_ERR);
		$response['error'] = $e->getMessage() === 'conflict' ? 'conflict' : 'invalid';
	}
	echo json_encode($response,JSON_INVALID_UTF8_SUBSTITUTE);
	$db->close();
	exit;
}
$demo = (new LmdbRouteDemoV1($entity,date('Y-m-d',strtotime('next monday')),$zone))->day();
$demo['mode'] = $mode;
$strings = [];
foreach (file(__DIR__.'/langs/en_US/lmdbadvancedplanning.lang', FILE_IGNORE_NEW_LINES) as $line) {
	if (strpos($line,'LmdbRoute_') !== 0) continue;
	$key = explode('=',$line,2)[0];
	$strings[substr($key,10)] = $langs->transnoentities($key);
}
foreach (['pencil'=>'Modify','cancel'=>'Cancel','save'=>'Save','none'=>'NoRecordFound'] as $name=>$key) $strings[$name] = $langs->transnoentities($key);
$strings['add'] = $langs->transnoentities('Add');
$config = ['ajax'=>!empty($conf->use_javascript_ajax),'roadsAvailable'=>$canRoute,'demo'=>$demo,'people'=>$availability->candidates(),'text'=>$strings,'token'=>newToken(),
	'currency'=>$conf->currency,'leave'=>isModEnabled('holiday')];
$id = GETPOSTINT('id',($validationPost || $taskPost || $fieldPost || $watchPost) ? 2 : 0);
if ($validationPost || $taskPost || $fieldPost || $watchPost) {
	$token = GETPOST('token','alpha',2);
	if ($id <= 0 || !is_string($token) || $token === '' || !hash_equals((string) currentToken(),$token)) accessforbidden();
}
if ($id) {
	require_once __DIR__.'/class/lmdbplanningroute.class.php';
	$draft = new LmdbPlanningRoute($db);
	try {
		$config['draft'] = $draft->loadDraft($id,$user,$entity,$config['people']);
	} catch (Throwable $e) {
		accessforbidden();
	}
	require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
	require_once __DIR__.'/class/routedepots.class.php';
	$depots = array_filter(LmdbRouteDepots::choices($db,$entity,$mysoc));
	$selectedDepot = $config['draft']['depotId'] ?? -1;
	if (($depots[$selectedDepot] ?? null) !== $config['draft']['depot']) {
		$selectedDepot = -1;
		$depots = array(-1=>$config['draft']['depot']) + $depots;
	}
	$config['taskUrl'] = DOL_URL_ROOT.'/projet/tasks/task.php?id=';
	$config['id'] = $id;
	$config['revision'] = (int) $draft->revision;
	$canManage = $user->hasRight('projet','creer') || $user->hasRight('projet','all','creer');
	$values = $config['draft'];
	$validated = (int) $draft->status === 1;
	$config['write'] = !$validated && $canManage;
	require_once __DIR__.'/class/routewatch.class.php';
	if ($taskPost) {
		$taskId = GETPOSTINT('taskid',2);
		if (!$config['write']) accessforbidden();
		require_once __DIR__.'/class/routeprojects.class.php';
		try {
			if ($taskId <= 0) throw new InvalidArgumentException('task');
			$draft->storeDraft($user,$entity,$values,$config['people'],GETPOSTINT('revision',2),$taskId);
			setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
		} catch (Throwable $e) {
			setEventMessages($langs->trans($e->getMessage()==='conflict' ? 'LmdbRoute_conflict' : 'LmdbTaskUnavailable'),null,'errors');
		}
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'?id='.$id.'#routeTask');
		exit;
	}
	if ($validationPost) {
		if (!$config['write']) accessforbidden();
		try {
			$draft->validateRoute($user,$entity,GETPOSTINT('revision',2),$config['people'],GETPOST('plan','aZ09',2));
			setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
		} catch (Throwable $e) {
			setEventMessages($langs->trans(['conflict'=>'LmdbRoute_conflict','watchChanged'=>'LmdbRoute_watchChanged'][$e->getMessage()] ?? 'LmdbValidationError'),null,'errors');
		}
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'?id='.$id);
		exit;
	}
	$watch = new LmdbRouteWatch($db);
	$scheduled = $watch->registered($entity);
	$canForecast = isModEnabled('lmdbweather') && $user->hasRight('lmdbweather','forecast','read');
	$ready = $canForecast && $scheduled !== null && LmdbRouteWatch::available();
	if ($watchPost) {
		$enable = GETPOST('action','aZ09',2) === 'watchroute';
		if (!$canManage || $scheduled === null || ($enable && !$ready)) accessforbidden();
		try {
			$windows = [];
			if ($enable) {
				$day = (new LmdbManualRouteV1($values,$entity,$zone))->day();
				$day['staff'] = $availability->apply($day['staff'],$day['date'],$config['people']);
				$sites = new LmdbSiteWeather($db,$user,$entity);
				if (!$validated) $result = (new LmdbDailyRoute($day,$entity,6000,$sites->prepare($day)))->solve($values['order'] ?? null);
				$windows = LmdbRouteWatch::windows($day,($validated ? $values['confirmedRoute']['stops'] : ($result['routes'][0]['stops'] ?? [])),$sites,dol_now());
			}
			$watch->configure($draft,$user,GETPOSTINT('revision',2),$windows);
			setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
		} catch (Throwable $e) {
			$key = ['conflict'=>'LmdbRoute_conflict','noLocation'=>'LmdbRoute_noLocation','noWindow'=>'LmdbWatchEmpty'][$e->getMessage()] ?? 'Error';
			setEventMessages($langs->trans($key),null,'errors');
		}
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'?id='.$id);
		exit;
	}
	$fields = ['depot'=>'depot','start'=>'departureDate','end'=>'endDate','tolerance'=>'limit','mode'=>'mode'];
	$choices = ['depot'=>$depots,'tolerance'=>[0=>$langs->trans('LmdbRoute_strict')]];
	foreach (range(15,240,15) as $minutes) $choices['tolerance'][$minutes] = '+'.$minutes.' min';
	foreach ($modes as $name) $choices['mode'][$name] = $langs->trans('LmdbRoute_'.$name);
	$edit = $config['write'] ? GETPOST('action','aZ09') : '';
	if ($fieldPost) {
		$key = GETPOST('field','aZ09',2);
		if (!$config['write'] || !is_string($key) || !isset($fields[$key])) accessforbidden();
		$returnUrl = dol_buildpath('/lmdbadvancedplanning/routes.php',1).'?id='.$id;
		if (GETPOST('cancel','alphanohtml',2)) {
			header('Location: '.$returnUrl);
			exit;
		}
		try {
			$next = $values;
			if ($key === 'start' || $key === 'end') {
				$month = GETPOSTINT('rdmonth',2);
				$dayNumber = GETPOSTINT('rdday',2);
				$year = GETPOSTINT('rdyear',2);
				if (!checkdate($month,$dayNumber,$year)) throw new InvalidArgumentException('date');
				$date = dol_print_date(dol_mktime(12,0,0,$month,$dayNumber,$year,0),'%Y-%m-%d','tzserver');
				if ($key === 'end' && $date !== $values['date']) throw new InvalidArgumentException('sameDay');
				$next['date'] = $date;
				$hour = GETPOST('rdhour','alphanohtml',2);
				$min = GETPOST('rdmin','alphanohtml',2);
				if (!is_string($hour) || !is_string($min) || !preg_match('/^[0-9]{1,2}$/D',$hour) || !preg_match('/^[0-9]{1,2}$/D',$min)) throw new InvalidArgumentException('hours');
				$next[$key] = sprintf('%02d:%02d',$hour,$min);
			} else {
				$value = GETPOST('route'.$key,'alphanohtml',2);
				if (!is_string($value) || !isset($choices[$key][$value])) throw new InvalidArgumentException('invalid');
				if ($key === 'depot') {
					if ((int) $value !== (int) $selectedDepot) {
						$next['depotId'] = (int) $value;
						$next['depot'] = $depots[$value];
						$next['matrix']['D'] = [];
						foreach (array_keys($next['matrix']) as $from) unset($next['matrix'][$from]['D']);
						unset($next['order'],$next['baseline']);
					}
				} elseif ($key === 'mode') {
					$next['mode'] = $value;
					if ($value === 'custom') {
						foreach ([0,1,2] as $idx) {
							$weight = GETPOST('weight'.$idx,'alphanohtml',2);
							if (!is_string($weight) || !preg_match('/^[0-9]{1,3}$/D',$weight)) throw new InvalidArgumentException('weights');
							$next['weights'][$idx] = (int) $weight;
						}
					}
				} else {
					$next['tolerance'] = (int) $value;
				}
			}
			if ($next !== $values) {
				$next = (new LmdbManualRouteV1($next,$entity,$zone))->day();
				new LmdbDailyRoute($next,$entity);
				$draft->storeDraft($user,$entity,$next,$config['people'],GETPOSTINT('revision',2));
				setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
			}
			header('Location: '.$returnUrl);
			exit;
		} catch (Throwable $e) {
			$reason = in_array($e->getMessage(),['conflict','weights','hours','date','sameDay'],true) ? $e->getMessage() : 'invalid';
			setEventMessages($langs->trans('LmdbRoute_invalid'),$reason === 'invalid' ? null : [$langs->trans('LmdbRoute_'.$reason)],'errors');
			$edit = 'editroute'.$key;
		}
	}
}
$view = GETPOST('view','aZ09');
if (!$id || !in_array($view,['team','roads','reports'],true)) $view = 'card';
$config['view'] = $view;
$addressHead = '';
if (isModEnabled('lmdbzoning') && dol_include_once('/lmdbzoning/class/geocoder.class.php')
	&& method_exists('LmdbZoningGeocoder','addressScript')) {
	$addressHead = LmdbZoningGeocoder::addressScript('route');
}
llxHeader($addressHead, $langs->trans('LmdbRoutes'), '', '', 0, 0,
	['/lmdbadvancedplanning/js/routes.js?v='.filemtime(__DIR__.'/js/routes.js')],
	['/lmdbadvancedplanning/css/routes.css?v='.filemtime(__DIR__.'/css/routes.css')]);
if ($id) {
	require_once __DIR__.'/lib/route.lib.php';
	$form = new Form($db);
	$object = $draft;
	$hookmanager->initHooks(array('lmdbplanningroutecard','globalcard'));
	lmdbRouteBanner($draft,$view);
	if ($view === 'card') {
		print '<div class="fichecenter"><div class="fichehalfleft"><table class="border tableforfield centpercent">';
		foreach ($fields as $key=>$label) {
			if ($key === 'tolerance') {
				print '</table></div><div class="fichehalfright"><table class="border tableforfield centpercent">';
			}
			$name = 'route'.$key;
			$selected = $key === 'depot' ? $selectedDepot : $values[$key];
			print '<tr><td class="titlefield">'.$form->editfieldkey('LmdbRoute_'.$label,$name,$selected,$draft,$config['write'],'select;').'</td><td class="valuefield">';
			if ($edit === 'edit'.$name) {
				print '<form method="post" id="routefield" name="routefield" action="'.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'">';
				foreach (['action'=>'setroutefield','field'=>$key,'id'=>$id,'token'=>newToken(),'revision'=>$draft->revision] as $param=>$val) {
					print '<input type="hidden" name="'.$param.'" value="'.dol_escape_htmltag((string) $val).'">';
				}
				if ($key === 'start' || $key === 'end') {
					print $form->selectDate(dol_stringtotime($values['date'].' '.$selected,0),'rd',1,1,0,'routefield',1,0,0,'','','','',1,'','','tzserver');
				} else {
					print Form::selectarray($name,$choices[$key],$selected,0,0,0,'',0,0,0,'',$key === 'depot' ? 'minwidth200 maxwidthonsmartphone' : 'minwidth100');
					if ($key === 'mode') {
						foreach (['travel','due','weather'] as $idx=>$weight) {
							print ' <label class="nowrap">'.$langs->trans('LmdbRoute_'.$weight).' <input type="number" class="width50 right" min="0" max="100" name="weight'.$idx.'" value="'.((int) $values['weights'][$idx]).'">%</label>';
						}
					}
				}
				print ' <input type="submit" class="smallpaddingimp nomarginbottom button" name="modify" value="'.$langs->trans('Modify').'">';
				print ' <input type="submit" class="smallpaddingimp nomarginbottom button button-cancel" formnovalidate name="cancel" value="'.$langs->trans('Cancel').'"></form>';
			} elseif ($key === 'start' || $key === 'end') {
				print dol_print_date(dol_stringtotime($values['date'].' '.$selected,0),'dayhour','tzserver');
			} else {
				print dol_escape_htmltag((string) ($choices[$key][$selected] ?? $selected));
				if ($key === 'mode' && $selected === 'custom') {
					foreach (['travel','due','weather'] as $idx=>$weight) print ' · '.$langs->trans('LmdbRoute_'.$weight).' '.((int) $values['weights'][$idx]).'%';
				}
			}
			print '</td></tr>';
		}
		print '</table></div></div><div class="clearboth"></div>';
	}
	print dol_get_fiche_end();
} else {
	$comparison = '<a href="'.dol_buildpath('/lmdbadvancedplanning/list.php',1).'">'.$langs->trans('LmdbRouteList').'</a> · ';
	if ($user->hasRight('projet','all','lire')) {
		require_once __DIR__.'/class/planningsnapshot.class.php';
		try {
			if (is_readable(LmdbPlanningSnapshot::path($entity))) {
				$comparison .= '<a href="'.dol_buildpath('/lmdbadvancedplanning/compare.php',1).'">'.$langs->trans('LmdbCompare').'</a> · ';
			}
		} catch (RuntimeException $e) {
			// Optional snapshot storage is not configured for this entity.
		}
	}
	print load_fiche_titre($langs->trans('LmdbRoutes'),$comparison.'<a href="'.dol_buildpath('/lmdbadvancedplanning/planning.php',1).'">'.$langs->trans('LmdbPlanning').'</a>','project');
}
if ($id && $view === 'card' && $scheduled !== null) require __DIR__.'/lib/routewatch.tpl.php';
if ($id && $validated) {
	require __DIR__.'/lib/route_validated.tpl.php';
} else {
	print '<template id="routeEdit">'.img_edit($langs->trans('Modify')).'</template><template id="routeUp">'.img_up('default',0,'imgupforline').'</template><template id="routeDown">'.img_down('default',0,'imgdownforline').'</template>';
	print '<section id="lmdb-routes" data-config="'.dol_escape_htmltag(json_encode($config,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE)).'"></section>';
}
if ($id && $view === 'card' && $config['write'] && !$edit) {
	require_once __DIR__.'/class/routeprojects.class.php';
	$langs->load('projects');
	$taskOptions = [];
	$used = array_column($values['jobs'],'taskId');
	foreach (LmdbRouteProjects::candidates($db,$user,$entity,$values['date'],true) as $tid=>$item) {
		if (!$item['reason'] && !in_array($tid,$used,true)) $taskOptions[$tid] = $item['label'].' · '.convertSecondToTime((int) ceil($item['seconds']),'allhourmin');
	}
	$return = dol_buildpath('/lmdbadvancedplanning/routes.php',1).'?id='.$id;
	print '<form method="post" id="routeTask" action="'.$return.'">';
	foreach (['action'=>'addtask','id'=>$id,'token'=>newToken(),'revision'=>$draft->revision] as $name=>$value) {
		print '<input type="hidden" name="'.$name.'" value="'.dol_escape_htmltag((string) $value).'">';
	}
	print '<table class="noborder centpercent"><tr class="liste_titre"><td colspan="2">'.$langs->trans('LmdbRoute_addJob').'</td></tr><tr class="oddeven"><td>';
	print '<label for="taskid">'.$langs->trans('Task').'</label> ';
	print Form::selectarray('taskid',$taskOptions,'',1,0,0,'required',0,0,0,'','minwidth300 maxwidthonsmartphone');
	if (!$taskOptions) print ' <small class="opacitymedium">'.$langs->trans('LmdbNoTasks').'</small> ';
	print dolGetButtonTitle($langs->trans('NewTask'),'','fa fa-plus-circle',DOL_URL_ROOT.'/projet/tasks.php?action=create&backtopage='.urlencode($return),'',true);
	print '</td><td class="right"><button class="button small"'.(!$taskOptions ? ' disabled' : '').'>'.$langs->trans('Add').'</button></td></tr></table></form>';
}
if ($view === 'card' && isModEnabled('lmdbweather') && $user->hasRight('lmdbweather','forecast','read')) print '<small class="opacitymedium"><a href="https://open-meteo.com/en/docs/meteofrance-api" target="_blank" rel="noreferrer">Open-Meteo · Météo-France</a> / <a href="https://api.met.no/" target="_blank" rel="noreferrer">MET Norway</a> · <a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noreferrer">CC BY 4.0</a></small>';
if ($id && $view === 'card') {
	print '<div class="tabsAction">';
	$action = '';
	$parameters = array('id'=>$id);
	$hookmanager->executeHooks('addMoreActionsButtons',$parameters,$object,$action);
	if (!$validated) print '<button type="button" class="butAction" id="routeCompute">'.$langs->trans('LmdbRoute_propose').'</button>';
	if ($config['write'] && !$edit) {
		print '<form method="post" class="inline-block" id="routeValidate" hidden action="'.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'">';
		foreach (['id'=>$id,'revision'=>$draft->revision,'token'=>newToken(),'action'=>'confirm_validate','plan'=>''] as $name=>$value) {
			print '<input type="hidden" name="'.$name.'" value="'.dol_escape_htmltag((string) $value).'">';
		}
		print '<button type="button" class="butAction" disabled>'.$langs->trans('Validate').'</button></form>';
	}
	print '</div>';
	print '<div class="fichecenter"><div class="fichehalfleft">';
	lmdbRouteDocuments($draft,$canManage);
	$form->showLinkedObjectBlock($draft);
	print '</div><div class="fichehalfright">';
	if (isModEnabled('agenda') && $user->hasRight('agenda','myactions','read')) {
		$formactions = new FormActions($db);
		$formactions->showactions($draft,$draft->element.'@'.$draft->module,0,1,'listactions',5);
	}
	print '</div></div>';
}
llxFooter();
$db->close();
