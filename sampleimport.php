<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit;
if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || !$user->admin || $user->socid
	|| !$user->hasRight('projet','all','lire') || !$user->hasRight('projet','all','creer') || !$user->hasRight('projet','creer')) accessforbidden();
require_once __DIR__.'/class/planningsnapshot.class.php';
require_once __DIR__.'/class/planningboard.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
$langs->loadLangs(['projects','lmdbadvancedplanning@lmdbadvancedplanning']);
$entity = (int)$conf->entity;
$file = LmdbPlanningSnapshot::path($entity);
$errors = '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
	$token = GETPOST('token','alpha',2);
	if (!$token || !hash_equals(currentToken(),$token) || GETPOSTINT('target') !== $entity) accessforbidden();
	$transaction = false;
	$created = false;
	$stage = 'file';
	try {
		$upload = $_FILES['source'] ?? [];
		if (($upload['error'] ?? -1)!==0 || !is_uploaded_file($upload['tmp_name']) || $upload['size']>50000
			|| basename($upload['name'])!=='planning-source.json'
			|| hash_file('sha256',$upload['tmp_name']) !== 'bd8f2cac2dd8bcdf52f623be6db6c3133a4bd7ce4d93f0c59be3003837d32833') throw new RuntimeException();
		$years = json_decode(file_get_contents($upload['tmp_name']),true,20,JSON_THROW_ON_ERROR);
		$stage = 'model';
		$pm = getDolGlobalString('PROJECT_ADDON','mod_project_simple');
		$tm = getDolGlobalString('PROJECT_TASK_ADDON','mod_task_simple');
		if (!preg_match('/^mod_project_\w+$/D',$pm) || !preg_match('/^mod_task_\w+$/D',$tm)
			|| getDolGlobalInt('MAIN_DISABLEDRAFTSTATUS') || getDolGlobalInt('MAIN_DISABLEDRAFTSTATUS_PROJECT')
			|| getDolGlobalInt('PROJECT_THIRDPARTY_REQUIRED')) throw new RuntimeException();
		require_once DOL_DOCUMENT_ROOT.'/core/modules/project/'.$pm.'.php';
		require_once DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$tm.'.php';
		$projectModel = new $pm();
		$taskModel = new $tm();
		$soc = new Societe($db);
		$stage = 'directory';
		if (!is_dir(dirname($file)) && dol_mkdir(dirname($file)) < 0) throw new RuntimeException();
		$handle = fopen($file,'xb');
		if (!$handle) throw new RuntimeException();
		$created = true;
		$stage = 'transaction';
		if (!$db->begin()) throw new RuntimeException();
		$transaction = true;
		$projects = $links = $days = [];
		foreach ($years as $year=>[$start,$length,$totals,$jobs]) {
			$base = new DateTimeImmutable($start);
			foreach ($jobs as [$row,$name,$rows]) {
				$stage = 'project-'.$year.'-'.$row;
				$key = trim($name);
				if (!isset($projects[$key])) {
					$title = '[PRO] '.$key;
					$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."projet WHERE entity=".$entity." AND title IN ('".$db->escape($title)."','".$db->escape($key)."')");
					if (!$resql || $db->num_rows($resql)) throw new RuntimeException();
					$project = new Project($db);
					$project->entity = $entity;
					$project->public = 0;
					$project->status = 0;
					$project->usage_task = 1;
					$project->title = $title;
					$project->ref = $projectModel->getNextValue($soc,$project);
					if (!is_string($project->ref) || !$project->ref || $project->create($user,1)<=0) throw new RuntimeException();
					$projects[$key] = (int)$project->id;
				}
				$stage = 'task-'.$year.'-'.$row;
				$task = new Task($db);
				$task->entity = $entity;
				$task->fk_project = $projects[$key];
				$task->label = $year.' · '.$key;
				$task->ref = $taskModel->getNextValue($soc,$task);
				foreach (['date_start','date_end'] as $i=>$field) {
					$date = $rows[$i][0];
					if (is_string($date) && preg_match('~^(\d\d)/(\d\d)/(\d{4})$~D',$date,$m)) {
						$task->$field = dol_mktime($i?23:0,$i?59:0,$i?59:0,(int)$m[2],(int)$m[1],(int)$m[3]);
					}
				}
				if (!is_string($task->ref) || !$task->ref || $task->create($user,1)<=0) throw new RuntimeException();
				$id = (int)$task->id;
				$links[$year][$row] = [$projects[$key],$id];
				foreach ($rows[0][5] as $offset=>$value) {
					if (!is_int($value) || $value<0) continue;
					$date = $base->modify('+'.$offset.' days')->format('Y-m-d');
					$days[] = "(".$id.",'".$db->escape($date)."',".$value.")";
				}
			}
		}
		$stage = 'days-'.count($days);
		if (count($projects)!==47 || count($days)!==513 || !$db->query("INSERT INTO ".MAIN_DB_PREFIX."lmdbplanning_day (fk_task,work_date,staff) VALUES ".implode(',',$days))) throw new RuntimeException();
		$stage = 'snapshot';
		$json = json_encode(compact('entity','years','links'),JSON_THROW_ON_ERROR);
		if (fwrite($handle,$json)!==strlen($json) || !fclose($handle)) throw new RuntimeException();
		$stage = 'commit';
		if (!$db->commit()) throw new RuntimeException();
		$transaction = false;
		$created = false;
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/compare.php',1));
		exit;
	} catch (Throwable $e) {
		if ($transaction) $db->rollback();
		if (isset($handle) && is_resource($handle)) fclose($handle);
		if ($created) unlink($file);
		$errors = $stage.' '.get_class($e).' '.$e->getLine();
	}
}
llxHeader();
print load_fiche_titre($langs->trans('LmdbCompare'));
print dol_escape_htmltag($errors).' '.dol_escape_htmltag(getDolGlobalString('PROJECT_ADDON')).' '.dol_escape_htmltag(getDolGlobalString('PROJECT_TASK_ADDON'));
if (!file_exists($file)) {
	print '<form method="post" enctype="multipart/form-data"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="target" value="'.$entity.'">';
	print '<input type="file" name="source" required><button class="button">'.$langs->trans('LmdbSeed').'</button></form>';
}
llxFooter();
