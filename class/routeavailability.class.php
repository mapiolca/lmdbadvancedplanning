<?php
/** Entity-local, permission-filtered busy intervals only. Never return event details. */
final class LmdbRouteAvailability
{
	private $db;
	private $entity;
	private $actor;

	public function __construct($db, $actor, int $entity)
	{
		$this->db = $db;
		$this->actor = $actor;
		$this->entity = $entity;
	}

	private function rows(string $sql): array
	{
		$res = $this->db->query($sql);
		if (!$res) throw new RuntimeException('availability');
		$list = [];
		while ($row = $this->db->fetch_object($res)) $list[] = $row;
		$this->db->free($res);
		return $list;
	}

	/** @return array<int,string> */
	public function candidates(): array
	{
		$user = $this->actor;
		if ($user->socid || !isModEnabled('agenda') || !$user->hasRight('agenda','myactions','read')) return [];
		$all = $user->hasRight('user','user','read') && $user->hasRight('agenda','allactions','read');
		if (isModEnabled('holiday')) {
			if (!$user->hasRight('holiday','read')) return [];
			$all = $all && $user->hasRight('holiday','readall');
		}
		$sql = "SELECT rowid, firstname, lastname, login FROM ".MAIN_DB_PREFIX."user WHERE statut=1 AND fk_soc IS NULL"
			." AND (entity=".$this->entity." OR (entity=0 AND rowid=".((int)$user->id)."))";
		if (!$all) $sql .= " AND rowid=".((int)$user->id);
		$list = [];
		foreach ($this->rows($sql." ORDER BY lastname,firstname,rowid") as $row) {
			$list[(int)$row->rowid] = trim($row->firstname.' '.$row->lastname) ?: $row->login;
		}
		return $list;
	}

	public function apply(array $staff, string $date, array $allowed): array
	{
		$ids = [];
		foreach ($staff as $i=>$person) {
			if (!is_array($person)) throw new InvalidArgumentException('staff');
			if (!isset($person['user'])) continue;
			$id = $person['user'];
			if (!is_int($id) || !isset($allowed[$id]) || isset($ids[$id])) throw new InvalidArgumentException('staff');
			$ids[$id] = $i;
			$staff[$i]['name'] = $allowed[$id];
		}
		if (!$ids) return $staff;
		$in = $this->db->sanitize(implode(',',array_keys($ids)));
		$day = $this->db->escape($date);
		$sql = "SELECT a.datep, a.datep2, a.fk_user_action AS owner, r.fk_element AS resource_id"
			." FROM ".MAIN_DB_PREFIX."actioncomm a LEFT JOIN ".MAIN_DB_PREFIX."actioncomm_resources r"
			." ON r.fk_actioncomm=a.id AND r.element_type='user' AND r.fk_element IN (".$in.")"
			." WHERE a.entity=".$this->entity." AND (a.fk_user_action IN (".$in.") OR r.fk_element IS NOT NULL)"
			." AND (a.transparency IS NULL OR a.transparency<>0) AND a.datep<='".$day." 23:59:59'"
			." AND (a.datep2>='".$day." 00:00:00' OR (a.datep2 IS NULL AND a.datep>='".$day." 00:00:00'))";
		foreach ($this->rows($sql) as $row) {
			$a = max($date.' 00:00:00',$row->datep);
			$b = min($date.' 23:59:00',$row->datep2 ?: $date.' 23:59:00');
			if ($a === $b && $a === $date.' 00:00:00' && $row->datep < $a) continue;
			if ($b <= $a) $b = $date.' 23:59:00';
			if (substr($b,17,2) !== '00') $b = min($date.' 23:59:00',date('Y-m-d H:i:00',strtotime($b)+60));
			foreach (array_unique([(int)$row->owner,(int)$row->resource_id]) as $id) {
				if (isset($ids[$id]) && $a < $b) $staff[$ids[$id]]['busy'][] = [substr($a,11,5),substr($b,11,5)];
			}
		}
		$sql = "SELECT rowid AS uid FROM ".MAIN_DB_PREFIX."user WHERE rowid IN (".$in.") AND entity IN (0,".$this->entity.")"
			." AND (dateemployment>'".$day."' OR dateemploymentend<'".$day."' OR datestartvalidity>'".$day." 00:00:00' OR dateendvalidity<'".$day." 23:59:59')";
		if (isModEnabled('holiday')) {
			$sql .= " UNION SELECT fk_user AS uid FROM ".MAIN_DB_PREFIX."holiday WHERE entity=".$this->entity
				." AND fk_user IN (".$in.") AND statut=3 AND date_debut<='".$day."' AND date_fin>='".$day."'";
		}
		foreach ($this->rows($sql) as $row) $staff[$ids[(int)$row->uid]]['free'] = [];
		return $staff;
	}
}
