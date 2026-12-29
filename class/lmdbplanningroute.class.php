<?php
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';

/** Private simulations. No appointments, interventions or resource reservations. */
class LmdbPlanningRoute extends CommonObject
{
	public $table_element_line = 'lmdbplanning_route_visit';
	public $fk_element = 'fk_route';
	protected $childtables = array('lmdbplanning_route_visit','lmdbplanning_route_link','lmdbplanning_watch');
	public $module = 'lmdbadvancedplanning';
	public $element = 'lmdbplanningroute';
	public $table_element = 'lmdbplanning_route';
	public $TRIGGER_PREFIX = 'LMDBPLANNINGROUTE';
	public $picto = 'fa-route';
	public $ismultientitymanaged = 1;
	public $isextrafieldmanaged = 0;
	public $label;
	public $route_date;
	public $scenario;
	public $revision = 1;
	public int $excludedCount = 0;
	public $fk_user_creat;
	public $fk_user_modif;
	public $fields = array(
		'rowid'=>array('type'=>'integer','label'=>'TechnicalID','enabled'=>1,'notnull'=>1,'position'=>1),
		'entity'=>array('type'=>'integer','label'=>'Entity','enabled'=>1,'notnull'=>1,'position'=>2),
		'ref'=>array('type'=>'varchar(128)','label'=>'Ref','enabled'=>1,'default'=>'(PROV)','notnull'=>1,'position'=>3),
		'label'=>array('type'=>'varchar(180)','label'=>'LmdbRoute_depot','enabled'=>1,'notnull'=>1,'position'=>4),
		'route_date'=>array('type'=>'date','label'=>'Date','enabled'=>1,'notnull'=>1,'position'=>5),
		'status'=>array('type'=>'smallint','label'=>'Status','enabled'=>1,'default'=>0,'notnull'=>1,'position'=>6),
		'revision'=>array('type'=>'integer','label'=>'Revision','enabled'=>1,'notnull'=>1,'position'=>7),
		'scenario'=>array('type'=>'mediumtext','label'=>'LmdbRoutes','enabled'=>1,'notnull'=>1,'position'=>8),
		'note_public'=>array('type'=>'html','label'=>'NotePublic','enabled'=>1,'position'=>12),
		'note_private'=>array('type'=>'html','label'=>'NotePrivate','enabled'=>1,'position'=>13),
		'date_creation'=>array('type'=>'datetime','label'=>'DateCreation','enabled'=>1,'position'=>9),
		'fk_user_creat'=>array('type'=>'integer','label'=>'Author','enabled'=>1,'notnull'=>1,'position'=>10),
		'fk_user_modif'=>array('type'=>'integer','label'=>'UserModif','enabled'=>1,'position'=>11)
	);

	public function __construct($db)
	{
		$this->db = $db;
	}

	public function documentDirectory(): string
	{
		global $conf;
		$base = $conf->lmdbadvancedplanning->multidir_output[(int) $this->entity] ?? null;
		$root = getMultidirOutput($this,$this->module,1);
		if (!$this->id || !$this->ref || !$base || !is_string($root) || !$root || str_starts_with($root,'error-')
			|| rtrim($root,'/') !== rtrim($base,'/').'/'.dol_sanitizeFileName($this->ref)) throw new RuntimeException('directory');
		$dir = rtrim($base,'/').'/'.$this->element;
		$path = $dir.'/'.dol_sanitizeFileName($this->ref);
		if (is_link($dir) || is_link($path)) throw new RuntimeException('directory');
		return $path;
	}

	public function getNomUrl($withpicto = 0)
	{
		return '<a href="'.dol_buildpath('/lmdbadvancedplanning/routes.php', 1).'?id='.(int) $this->id.'">'
			.($withpicto ? img_picto('', $this->picto, 'class="pictofixedwidth"') : '').dol_escape_htmltag($this->ref).'</a>';
	}

	public function getLibStatut($mode = 5)
	{
		global $langs;
		$validated = (int) $this->status === 1;
		$text = $langs->trans($validated ? 'LmdbValidated' : 'Draft');
		return dolGetStatus($text,$text,'',$validated ? 'status4' : 'status0',$mode);
	}

	/** Freeze the accepted itinerary only. Never copy calendar entries into the snapshot.
	 * @param array<int,string> $people
	 */
	public function validateRoute(User $user, int $entity, int $expected, array $people, string $fingerprint): void
	{
		global $conf;
		if ($entity < 1 || $entity !== (int) $conf->entity || !$user->id || $user->socid
			|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))
			|| (!$user->hasRight('projet','creer') && !$user->hasRight('projet','all','creer'))) throw new RuntimeException('access');
		$db = $this->db;
		$id = (int) $this->id;
		$data = $this->loadDraft($id,$user,$entity,$people);
		if ((int) $this->status !== 0 || (int) $this->revision !== $expected) throw new RuntimeException('conflict');
		$day = (new LmdbManualRouteV1($data,$entity,date_default_timezone_get()))->day();
		$day['staff'] = (new LmdbRouteAvailability($db,$user,$entity))->apply($day['staff'],$day['date'],$people);
		$forecasts = (new LmdbSiteWeather($db,$user,$entity))->prepare($day);
		$result = (new LmdbDailyRoute($day,$entity,6000,$forecasts))->solve($day['order'] ?? null);
		$route = $result['routes'][0] ?? [];
		if (!$fingerprint || $fingerprint !== LmdbDailyRoute::validationKey($route,isset($day['order']))) throw new RuntimeException('conflict');
		// Never silently retain alerts on a different time slot after re-optimisation.
		$stored = json_decode(base64_decode($this->scenario,true),true,32,JSON_THROW_ON_ERROR);
		LmdbSiteWeather::attachForecasts($route,$day,$forecasts);
		$stored['confirmedRoute'] = $route;
		if (!$db->begin()) throw new RuntimeException('draft');
		try {
			$res = $db->query('SELECT revision FROM '.MAIN_DB_PREFIX.$this->table_element.' WHERE rowid='.$id.' AND entity='.$entity
				.' AND status=0 AND fk_user_creat='.(int) $user->id.' FOR UPDATE');
			if (!$res || !($row = $db->fetch_object($res)) || (int) $row->revision !== $expected) throw new RuntimeException('conflict');
			$watch = new LmdbRouteWatch($db);
			if ($watch->registered($entity) !== null) {
				$times = $db->query('SELECT slot_code,starts_at,ends_at FROM '.MAIN_DB_PREFIX.'lmdbplanning_watch WHERE entity='.$entity.' AND fk_route='.$id.' AND revision='.$expected.' FOR UPDATE');
				if (!$times) throw new RuntimeException('draft');
				$stops = array_column($route['stops'],null,'id');
				$date = new DateTimeImmutable($day['date'],new DateTimeZone($day['timezone']));
				while ($time = $db->fetch_object($times)) {
					$stop = $stops[$time->slot_code] ?? null;
					if (!$stop || $date->setTime(intdiv($stop['begin'],60),$stop['begin']%60)->getTimestamp() !== (int) $time->starts_at
						|| (int) $time->ends_at-(int) $time->starts_at !== 60*($stop['time']-$stop['begin'])) throw new RuntimeException('watchChanged');
				}
			}
			$this->oldcopy = clone $this;
			$this->scenario = base64_encode(json_encode($stored,JSON_THROW_ON_ERROR));
			$this->status = 1;
			// Revision identifies the unchanged itinerary monitored by the weather job.
			$this->context['trigger_reason'] = 'status_change';
			$this->context['changed_fields'] = ['status'];
			if ($this->updateCommon($user) <= 0 || !$db->commit()) throw new RuntimeException('draft');
		} catch (Throwable $e) {
			$db->rollback();
			throw $e;
		}
	}

	/** @param array<int,string> $people
	 * @return array<string,mixed>
	 */
	public function loadDraft(int $id, User $user, int $entity, array $people): array
	{
		if ($id < 1 || $this->fetchCommon($id, null, ' AND t.entity='.$entity.' AND t.status IN (0,1) AND t.fk_user_creat='.(int) $user->id, 1) <= 0) {
			throw new RuntimeException('draft');
		}
		$data = json_decode(base64_decode($this->scenario, true), true, 32, JSON_THROW_ON_ERROR);
		// Legacy snapshots are converted transactionally on their next save.
		if (!isset($data['jobs'])) {
			$data['jobs'] = array();
			$ranks = array();
			$visits = $this->db->query('SELECT * FROM '.MAIN_DB_PREFIX.$this->table_element_line.' WHERE entity='.$entity.' AND fk_route='.$id.' ORDER BY input_position');
			if (!$visits) throw new RuntimeException('draft');
			while ($visit = $this->db->fetch_object($visits)) {
				$job = json_decode(base64_decode($visit->scenario,true),true,32,JSON_THROW_ON_ERROR);
				if (($job['id'] ?? null) !== $visit->slot_code) throw new RuntimeException('draft');
				unset($job['taskId']);
				if (!empty($visit->fk_task)) $job['taskId'] = (int) $visit->fk_task;
				$data['jobs'][] = $job;
				if ($visit->rang > 0) $ranks[(int) $visit->rang] = $visit->slot_code;
			}
			if (count($data['jobs']) !== $data['visitCount']) throw new RuntimeException('draft');
			unset($data['visitCount']);
			if ($ranks) {
				ksort($ranks);
				$data['order'] = array_values($ranks);
			}
		}
		$res = $this->db->query('SELECT slot_code,fk_project,fk_user FROM '.MAIN_DB_PREFIX.'lmdbplanning_route_link WHERE entity='.$entity.' AND fk_route='.$id);
		if (!$res) throw new RuntimeException('draft');
		$links = array();
		while ($row = $this->db->fetch_object($res)) $links[$row->slot_code] = $row;
		foreach ($data['jobs'] as $i=>$job) {
			$link = $links['p'.$job['id']] ?? null;
			if (isset($job['taskId'])) {
				if (!$link) throw new RuntimeException('project');
				$task = $this->db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'projet_task WHERE entity='.$entity.' AND fk_projet='.(int) $link->fk_project.' AND rowid='.(int) $job['taskId']);
				if (!$task || !$this->db->num_rows($task)) throw new RuntimeException('task');
			}
			if (!$link) continue;
			$p = new Project($this->db);
			if ($p->fetch((int) $link->fk_project) <= 0 || (int) $p->entity !== $entity || $p->restrictedProjectArea($user,'read') <= 0) throw new RuntimeException('project');
			$data['jobs'][$i]['projectId'] = (int) $p->id;
		}
		foreach ($data['staff'] as $i=>$person) {
			$link = $links['u'.$person['id']] ?? null;
			if (!$link) continue;
			if (!isset($people[$link->fk_user])) throw new RuntimeException('staff');
			$data['staff'][$i]['user'] = (int) $link->fk_user;
			$data['staff'][$i]['name'] = $people[$link->fk_user];
		}
		$this->excludedCount = isset($data['confirmedRoute']) ? count($data['confirmedRoute']['excluded'] ?? [])
			: (isset($data['order']) ? count($data['jobs']) - count($data['order']) : 0);
		return $data;
	}

	/** @param array<string,mixed> $data Validated input only, before calendar enrichment.
	 * @param array<int,string> $people
	 */
	public function storeDraft(User $user, int $entity, array $data, array $people, int $expected, int $addTask = 0): void
	{
		if ($user->socid || $entity < 1 || (int) $user->id <= 0 || $data['entity'] !== $entity
			|| (!$user->hasRight('projet','creer') && !$user->hasRight('projet','all','creer'))) throw new RuntimeException('draft');
		$db = $this->db;
		if (!$db->begin()) throw new RuntimeException('draft');
		try {
			unset($data['confirmedRoute']);
			$links = array();
			$existing = array();
			if ($this->id > 0) {
				$res = $db->query('SELECT revision FROM '.MAIN_DB_PREFIX.'lmdbplanning_route WHERE entity='.$entity.' AND rowid='.(int) $this->id
					.' AND status=0 AND fk_user_creat='.(int) $user->id.' FOR UPDATE');
				if (!$res || !($row = $db->fetch_object($res)) || (int) $row->revision !== $expected) throw new RuntimeException('conflict');
				$old = $this->loadDraft((int) $this->id, $user, $entity, $people);
				if (($data['depotId'] ?? null) !== ($old['depotId'] ?? null) || $data['depot'] !== $old['depot']) {
					require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
					require_once __DIR__.'/routedepots.class.php';
					global $mysoc;
					$depots = LmdbRouteDepots::choices($db,$entity,$mysoc);
					if (!is_int($data['depotId'] ?? null) || ($depots[$data['depotId']] ?? '') !== $data['depot']) throw new RuntimeException('depot');
				}
				foreach ($old['jobs'] as $job) $existing[$job['id']] = $job;
				if ($addTask > 0) {
					$data = $old;
					$tasks = LmdbRouteProjects::candidates($db,$user,$entity,$data['date'],true);
					LmdbRouteProjects::appendTask($db,$user,$entity,$data,$tasks,$addTask);
					new LmdbDailyRoute($data,$entity);
					$existing['K'.$addTask] = $data['jobs'][count($data['jobs'])-1];
				}
				$this->oldcopy = clone $this;
			} elseif ($expected !== 0) {
				throw new RuntimeException('conflict');
			}
			foreach ($data['jobs'] as $i=>$job) {
				$project = $job['projectId'] ?? null;
				$prior = $existing[$job['id']] ?? [];
				if ($this->id > 0 && ($project !== ($prior['projectId'] ?? null) || ($job['taskId'] ?? null) !== ($prior['taskId'] ?? null))) throw new RuntimeException('project');
				if ($project) $links['p'.$job['id']] = array((int) $project, null);
				unset($data['jobs'][$i]['projectId']);
			}
			foreach ($data['staff'] as $i=>$person) {
				if (!isset($person['user'])) continue;
				if (!isset($people[$person['user']])) throw new RuntimeException('staff');
				$links['u'.$person['id']] = array(null, (int) $person['user']);
				unset($data['staff'][$i]['user'], $data['staff'][$i]['name']);
			}
			$this->entity = $entity;
			$this->fk_user_creat = (int) $user->id;
			$this->status = 0;
			$this->revision = $expected + 1;
			$this->label = trim($data['depot']);
			$this->route_date = dol_stringtotime($data['date'], 0);
			// Snapshot of editable simulation inputs, never the solver output or calendar records.
			$jobs = $data['jobs'];
			$order = $data['order'] ?? array();
			if (!is_array($order) || count(array_unique($order)) !== count($order) || array_diff($order,array_column($jobs,'id'))) throw new RuntimeException('order');
			$data['visitCount'] = count($jobs);
			unset($data['jobs'],$data['order']);
			$this->scenario = base64_encode(json_encode($data, JSON_THROW_ON_ERROR));
			if (!$this->id) $this->ref = '(PROV)';
			$result = $this->id ? $this->updateCommon($user) : $this->createCommon($user);
			if ($result <= 0) throw new RuntimeException('draft');
			$this->saveVisits($jobs,$order,$entity);
			$table = MAIN_DB_PREFIX.'lmdbplanning_route_link';
			if (!$db->query('DELETE FROM '.$table.' WHERE entity='.$entity.' AND fk_route='.(int) $this->id)) throw new RuntimeException('draft');
			foreach ($links as $slot=>[$project,$person]) {
				$sql = "INSERT INTO ".$table." (entity,fk_route,slot_code,fk_project,fk_user) VALUES (".$entity.",".(int) $this->id.",'".$db->escape($slot)."',".($project ?? 'NULL').",".($person ?? 'NULL').")";
				if (!$db->query($sql)) throw new RuntimeException('draft');
			}
			if (!$db->commit()) throw new RuntimeException('draft');
		} catch (Throwable $e) {
			$db->rollback();
			throw $e;
		}
	}

	/** @param list<array<string,mixed>> $jobs
	 *  @param list<string> $order
	 */
	private function saveVisits(array $jobs, array $order, int $entity): void
	{
		$db = $this->db;
		$table = MAIN_DB_PREFIX.$this->table_element_line;
		$scope = 'entity='.$entity.' AND fk_route='.(int) $this->id;
		$res = $db->query('SELECT rowid,slot_code FROM '.$table.' WHERE '.$scope.' FOR UPDATE');
		if (!$res) throw new RuntimeException('draft');
		$remaining = $ids = array();
		while ($row = $db->fetch_object($res)) $remaining[$row->slot_code] = (int) $row->rowid;
		foreach ($jobs as $i=>$job) {
			$key = $job['id'];
			$task = (int) ($job['taskId'] ?? 0);
			unset($job['taskId']);
			$payload = base64_encode(json_encode($job,JSON_THROW_ON_ERROR));
			if (isset($remaining[$key])) {
				$id = $remaining[$key];
				unset($remaining[$key]);
				if (!$db->query("UPDATE ".$table." SET rang=0,input_position=".(int) $i.",scenario='".$db->escape($payload)."' WHERE ".$scope." AND rowid=".$id)) throw new RuntimeException('draft');
			} else {
				if (!$db->query("INSERT INTO ".$table." (entity,fk_route,slot_code,input_position,scenario".($task ? ",fk_task" : "").") VALUES (".$entity.",".(int) $this->id.",'".$db->escape($key)."',".(int) $i.",'".$db->escape($payload)."'".($task ? ','.$task : '').")")) throw new RuntimeException('draft');
				$id = (int) $db->last_insert_id($table);
				if ($id <= 0) throw new RuntimeException('draft');
			}
			$ids[$key] = $id;
		}
		foreach ($remaining as $id) {
			if (!$db->query('DELETE FROM '.$table.' WHERE '.$scope.' AND rowid='.$id)) throw new RuntimeException('draft');
		}
		foreach (array_values($order) as $position=>$key) {
			if ($this->updateRangOfLine($ids[$key],$position+1)<0) throw new RuntimeException('order');
		}
	}

	public function delete($user, $notrigger = 0)
	{
		global $conf;
		if (!$user->id || $user->socid || !isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet')
			|| (!$user->hasRight('projet','supprimer') && !$user->hasRight('projet','all','supprimer'))
			|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) return -1;
		require_once __DIR__.'/routeavailability.class.php';
		$entity = (int) $conf->entity;
		if (!$this->db->begin()) return -1;
		try {
			$res = $this->db->query('SELECT revision FROM '.MAIN_DB_PREFIX.$this->table_element.' WHERE rowid='.(int) $this->id.' AND entity='.$entity.' AND status=0 AND fk_user_creat='.(int) $user->id.' FOR UPDATE');
			if (!$res || !($row = $this->db->fetch_object($res)) || (int) $row->revision !== (int) $this->revision) throw new RuntimeException('conflict');
			$this->loadDraft((int) $this->id,$user,$entity,(new LmdbRouteAvailability($this->db,$user,$entity))->candidates());
			if ($this->deleteCommon($user,$notrigger,1)<=0 || !$this->db->commit()) throw new RuntimeException('draft');
			return 1;
		} catch (Throwable $e) {
			$this->db->rollback();
			$this->error = 'Error';
			return -1;
		}
	}
}
