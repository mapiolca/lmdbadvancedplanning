<?php
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';

/** Private simulations. No appointments, interventions or resource reservations. */
class LmdbPlanningRoute extends CommonObject
{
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
		return dolGetStatus($langs->trans('Draft'), $langs->trans('Draft'), '', 'status0', $mode);
	}

	/** @param array<int,string> $people
	 * @return array<string,mixed>
	 */
	public function loadDraft(int $id, User $user, int $entity, array $people): array
	{
		if ($id < 1 || $this->fetchCommon($id, null, ' AND t.entity='.$entity.' AND t.status=0 AND t.fk_user_creat='.(int) $user->id, 1) <= 0) {
			throw new RuntimeException('draft');
		}
		$data = json_decode(base64_decode($this->scenario, true), true, 32, JSON_THROW_ON_ERROR);
		$res = $this->db->query('SELECT slot_code,fk_project,fk_user FROM '.MAIN_DB_PREFIX.'lmdbplanning_route_link WHERE entity='.$entity.' AND fk_route='.$id);
		if (!$res) throw new RuntimeException('draft');
		$links = array();
		while ($row = $this->db->fetch_object($res)) $links[$row->slot_code] = $row;
		foreach ($data['jobs'] as $i=>$job) {
			$link = $links['p'.$job['id']] ?? null;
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
		return $data;
	}

	/** @param array<string,mixed> $data Validated input only, before calendar enrichment.
	 * @param array<int,string> $people
	 */
	public function storeDraft(User $user, int $entity, array $data, array $people, int $expected): void
	{
		if ($user->socid || $entity < 1 || (int) $user->id <= 0 || $data['entity'] !== $entity
			|| (!$user->hasRight('projet','creer') && !$user->hasRight('projet','all','creer'))) throw new RuntimeException('draft');
		$db = $this->db;
		if (!$db->begin()) throw new RuntimeException('draft');
		try {
			$links = array();
			$existing = array();
			if ($this->id > 0) {
				$res = $db->query('SELECT revision FROM '.MAIN_DB_PREFIX.'lmdbplanning_route WHERE entity='.$entity.' AND rowid='.(int) $this->id
					.' AND status=0 AND fk_user_creat='.(int) $user->id.' FOR UPDATE');
				if (!$res || !($row = $db->fetch_object($res)) || (int) $row->revision !== $expected) throw new RuntimeException('conflict');
				$old = $this->loadDraft((int) $this->id, $user, $entity, $people);
				// Keep the departure snapshot with the travel times it was calculated for.
				if (isset($old['depotId'])) {
					if ($data['depot'] !== $old['depot']) throw new RuntimeException('depot');
					$data['depotId'] = $old['depotId'];
				} else unset($data['depotId']);
				foreach ($old['jobs'] as $job) $existing[$job['id']] = $job['projectId'] ?? null;
				$this->oldcopy = clone $this;
			} elseif ($expected !== 0) {
				throw new RuntimeException('conflict');
			}
			foreach ($data['jobs'] as $i=>$job) {
				$project = $job['projectId'] ?? null;
				if ($this->id > 0 && $project !== ($existing[$job['id']] ?? null)) throw new RuntimeException('project');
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
			$this->scenario = base64_encode(json_encode($data, JSON_THROW_ON_ERROR));
			if (!$this->id) $this->ref = '(PROV)';
			$result = $this->id ? $this->updateCommon($user) : $this->createCommon($user);
			if ($result <= 0) throw new RuntimeException('draft');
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
}
