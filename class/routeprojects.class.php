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

	/** @return array<int,array{label:string,seconds:float,staff:int,due:?string,reason:string}> */
	public static function candidates($db, User $user, int $entity, string $date): array
	{
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		if ($user->socid || (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) return array();
		$sql = "SELECT p.ref,p.title,p.datee AS due,t.fk_projet,t.progress,t.fk_statut,t.planned_workload,e.lmdb_required_staff"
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
		return self::estimate($rows,getDolGlobalInt('LMDBADVANCEDPLANNING_ROUTE_CAP',468));
	}
}
