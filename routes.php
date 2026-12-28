<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit('Dolibarr unavailable');

if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || (int) ($conf->entity ?? 0) <= 0 || (int) $user->id <= 0 || $user->socid
	|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) {
	accessforbidden();
}
require_once __DIR__.'/class/routesource.class.php';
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
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	$token = GETPOST('token','alpha',2);
	if (!is_string($token) || $token === '' || !hash_equals((string)currentToken(),$token)) accessforbidden();
	$response = ['token'=>newToken()];
	try {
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
		$result = (new LmdbDailyRoute($day,$entity))->solve($order);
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
		$result['reports'] = LmdbRouteReportsV1::suggest($day,$future,array_keys($excluded));
		foreach ($result['routes'] as &$route) {
			$route['price'] = $route['amount'] === null ? null : price(price2num($route['amount'],'MT'),0,$langs,1,-1,-1,$conf->currency);
		}
		unset($route);
		if ($result['limited']) dol_syslog('LmdbDailyRoute bounded search attempts='.$result['attempts'],LOG_INFO);
		if ($day['mode'] !== $mode) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
			if (dol_set_user_param($db,$conf,$user,['LMDB_ROUTE_MODE'=>$day['mode']]) < 0) throw new RuntimeException('mode');
		}
		$_SESSION['lmdb_route_matrix'][$cacheId] = $cache;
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
		}
		$response['result'] = $result;
		$response['loaded'] = date('H:i:s',$cache['at']);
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
$config = ['demo'=>$demo,'people'=>$availability->candidates(),'text'=>$strings,'token'=>newToken(),
	'currency'=>$conf->currency,'leave'=>isModEnabled('holiday')];
$id = GETPOSTINT('id');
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
	$config['depots'] = $depots;
	$config['id'] = $id;
	$config['revision'] = (int) $draft->revision;
	$config['write'] = $user->hasRight('projet','creer') || $user->hasRight('projet','all','creer');
}
llxHeader('', $langs->trans('LmdbRoutes'), '', '', 0, 0,
	['/lmdbadvancedplanning/js/routes.js?v='.filemtime(__DIR__.'/js/routes.js')],
	['/lmdbadvancedplanning/css/routes.css?v='.filemtime(__DIR__.'/css/routes.css')]);
if ($id) {
	require_once __DIR__.'/lib/route.lib.php';
	$form = new Form($db);
	$object = $draft;
	$hookmanager->initHooks(array('lmdbplanningroutecard','globalcard'));
	lmdbRouteBanner($draft,'card');
	print '<table class="border centpercent"><tr><td class="titlefield"><label for="routedepot">'.$langs->trans('LmdbRoute_depot').'</label></td><td>';
	print Form::selectarray('routedepot',$depots,$selectedDepot,0,0,0,'',0,0,(int) !$config['write'],'','minwidth300');
	print '</td></tr></table>';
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
print '<template id="routeUp">'.img_up('default',0,'imgupforline').'</template><template id="routeDown">'.img_down('default',0,'imgdownforline').'</template>';
print '<section id="lmdb-routes" data-config="'.dol_escape_htmltag(json_encode($config,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE)).'"></section>';
if ($id) {
	print '<div class="tabsAction">';
	$action = '';
	$parameters = array('id'=>$id);
	$hookmanager->executeHooks('addMoreActionsButtons',$parameters,$object,$action);
	if ($config['write']) print '<button type="button" class="butAction" id="routeSave">'.$langs->trans('LmdbRoute_saveDraft').'</button>';
	print '<button type="button" class="butAction" id="routeCompute">'.$langs->trans('LmdbRoute_calculate').'</button></div>';
	print '<div class="fichecenter"><div class="fichehalfleft">';
	lmdbRouteDocuments($draft,$config['write']);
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
