<?php
/** Remaining tasks are sequential. Workload is in person-seconds. */
final class LmdbRouteProjects
{
	/** @param iterable<object> $tasks
	 * @return array<int,array{label:string,seconds:float,staff:int,due:?string,reason:string}>
	 */
	public static function estimate(iterable $tasks, int $minutes = 468): array
	{
		$projects = array();
		foreach ($tasks as $task) {
			if ((int) $task->progress >= 100 || !in_array((int) $task->fk_statut, array(0,1,2), true)) continue;
			$id = (int) $task->fk_projet;
			$projects[$id] ??= array('label'=>$task->ref.' · '.$task->title, 'seconds'=>0.0, 'staff'=>0, 'due'=>$task->due ? substr($task->due,0,10) : null, 'reason'=>'');
			$staff = (int) $task->lmdb_required_staff;
			if ($staff < 1 || !is_numeric($task->planned_workload) || $task->planned_workload <= 0) {
				$projects[$id]['reason'] = 'LmdbIncomplete';
				continue;
			}
			$projects[$id]['seconds'] += (float) $task->planned_workload / $staff;
			$projects[$id]['staff'] = max($staff, $projects[$id]['staff']);
		}
		foreach ($projects as $id=>$p) {
			if (!$p['reason'] && $p['seconds'] >= $minutes * 60 - 1e-8) $projects[$id]['reason'] = 'LmdbFullDay';
		}
		return $projects;
	}

	/** @return array<int,array{label:string,seconds:float,staff:int,due:?string,reason:string,projectId?:int}> */
	public static function candidates($db, User $user, int $entity, string $date, bool $byTask = false): array
	{
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		if ($user->socid || (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) return array();
		$sql = "SELECT p.ref,p.title,p.datee AS due,t.rowid AS taskid,t.label,t.ref AS taskref,t.datee AS deadline,t.dateo AS starts,t.fk_projet,t.progress,t.fk_statut,t.planned_workload,e.lmdb_required_staff"
			." FROM ".MAIN_DB_PREFIX."projet p JOIN ".MAIN_DB_PREFIX."projet_task t ON t.fk_projet=p.rowid AND t.entity=p.entity"
			." LEFT JOIN ".MAIN_DB_PREFIX."projet_task_extrafields e ON e.fk_object=t.rowid"
			." WHERE p.entity=".$entity." AND p.fk_statut=1 AND (p.dateo IS NULL OR p.dateo <= '".$db->escape($date)."')";
		if (!$user->hasRight('projet','all','lire')) {
			$ids = (new Project($db))->getProjectsAuthorizedForUser($user, 0, 1, 0);
			if (!$ids || !preg_match('/^[0-9]+(,[0-9]+)*$/D', (string) $ids)) return array();
			$sql .= " AND p.rowid IN (".$db->sanitize($ids).")";
		}
		$res = $db->query($sql." ORDER BY p.datee IS NULL,p.datee,p.ref,t.rowid");
		if (!$res) throw new RuntimeException('projects');
		$rows = (static function () use ($db, $res) {
			while ($row = $db->fetch_object($res)) yield $row;
		})();
		$cap = getDolGlobalInt('LMDBADVANCEDPLANNING_ROUTE_CAP',468);
		return $byTask ? self::tasks($rows,$date,$cap) : self::estimate($rows,$cap);
	}

	/** @param iterable<object> $rows
	 * @return array<int,array{label:string,seconds:float,staff:int,due:?string,reason:string,projectId:int}>
	 */
	public static function tasks(iterable $rows, string $date, int $cap): array
	{
		$tasks = [];
		foreach ($rows as $row) {
			if ($row->starts && substr($row->starts,0,10) > $date) continue;
			$pid = (int) $row->fk_projet;
			$item = self::estimate([$row], $cap)[$pid] ?? null;
			if (!$item) continue;
			$item['label'] = $row->ref.' · '.$row->taskref.' · '.$row->label;
			if ($row->deadline) $item['due'] = substr($row->deadline,0,10);
			$item['projectId'] = $pid;
			$tasks[(int) $row->taskid] = $item;
		}
		return $tasks;
	}

	/** Build the initial simulation snapshot from an authorized task, never from browser fields.
	 * @param array<string,mixed> $day
	 * @param array<int,array<string,mixed>> $tasks
	 */
	public static function appendTask($db, User $user, int $entity, array &$day, array $tasks, int $id): void
	{
		$item = $tasks[$id] ?? null;
		if (!$item || $item['reason'] || count($day['jobs']) >= 32 || in_array($id,array_column($day['jobs'],'taskId'),true)) {
			throw new InvalidArgumentException('task');
		}
		require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
		require_once __DIR__.'/projectsite.class.php';
		$project = new Project($db);
		$task = new Task($db);
		if ($project->fetch($item['projectId']) <= 0 || (int) $project->entity !== $entity || $project->restrictedProjectArea($user,'read') <= 0
			|| $task->fetch($id) <= 0 || (int) $task->fk_project !== (int) $project->id) throw new RuntimeException('project');
		$place = null;
		if (isModEnabled('societe') && $user->hasRight('societe','contact','lire') && $user->hasRight('societe','lire')) {
			$site = LmdbProjectSite::read($project,$user,$entity)['source'];
			if ($site && ($site->address || $site->town)) $place = dol_trunc(str_replace(["\n","\r"],' ',$site->getFullAddress(0, ', ')),60);
		}
		$key = 'K'.$id;
		$services = [];
		$weather = isModEnabled('lmdbweather') && $user->hasRight('lmdbweather','forecast','read') ? 'forecast' : 'unknown';
		foreach (self::services($db,$task,$user,$entity) as $label) {
			$services[] = ['name'=>dol_trunc($label,55),'staff'=>$item['staff'],'weather'=>$weather];
		}
		$day['jobs'][] = ['id'=>$key,'taskId'=>$id,'projectId'=>(int) $project->id,'name'=>dol_trunc($item['label'],55),
			'place'=>$place,'duration'=>(int) ceil($item['seconds']/60),'due'=>$item['due'],'services'=>$services,
			'status'=>$item['due'] && $item['due'] > $day['date'] ? 'upcoming' : 'due','windows'=>[[$day['start'],$day['end']]]];
		$day['matrix'][$key] = [];
		unset($day['order'],$day['baseline']);
	}

	/** @return list<string> */
	private static function services($db, Task $task, User $user, int $entity): array
	{
		$fallback = [(string) $task->label];
		if (!isModEnabled('service') || !$user->hasRight('service','lire')) return $fallback;
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$task->fetch_optionals();
		$ids = array_filter(explode(',',(string) ($task->array_options['options_lmdb_services'] ?? '')));
		if (!$ids) return $fallback;
		$options = [];
		if (isModEnabled('powerplantpv') && $user->hasRight('powerplantpv','maintenance','read')
			&& dol_include_once('/powerplantpv/lib/powerplantpv_maintenance.lib.php') && function_exists('powerplantpvMaintenanceServiceOptions')) {
			$options = powerplantpvMaintenanceServiceOptions();
		}
		$names = [];
		foreach (array_unique($ids) as $id) {
			if (!ctype_digit($id)) continue;
			$product = new Product($db);
			if ($product->fetch((int) $id) <= 0 || (int) $product->entity !== $entity || (int) $product->type !== 1) continue;
			$labels = [];
			if ($options) {
				$product->fetch_optionals();
				$selected = explode(',',(string) ($product->array_options['options_powerplantpv_maintenance_services'] ?? ''));
				$labels = array_intersect_key($options,array_flip($selected));
			}
			if (!$labels) $names[] = $product->label;
			foreach ($labels as $label) $names[] = $product->ref.' · '.$label;
		}
		return $names ?: $fallback;
	}
}
