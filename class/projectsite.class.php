<?php

require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

final class LmdbProjectSite
{
	/** @return array{link:int,id:int,source:Contact|Societe|null} */
	public static function read(Project $project, User $user, int $entity, bool $lock = false): array
	{
		$db = $project->db;
		$sql = "SELECT p.rowid, tc.active, ec.rowid AS linkid, ec.fk_socpeople, ec.statut"
			." FROM ".MAIN_DB_PREFIX."projet p JOIN ".MAIN_DB_PREFIX."c_type_contact tc"
			." ON tc.element='project' AND tc.source='external' AND tc.code='PROJECTADD'"
			." LEFT JOIN ".MAIN_DB_PREFIX."element_contact ec ON ec.element_id=p.rowid AND ec.fk_c_type_contact=tc.rowid"
			." WHERE p.rowid=".(int) $project->id." AND p.entity=".$entity.($lock ? ' FOR UPDATE' : '');
		$res = $db->query($sql);
		if (!$res || (int) $db->num_rows($res) !== 1 || !is_object($row = $db->fetch_object($res))
			|| !$row->active || ($row->linkid && (int) $row->statut !== 4)) {
			throw new RuntimeException('LmdbSiteError');
		}
		$id = (int) $row->fk_socpeople;
		$source = null;
		if ($id) {
			$source = self::contact($project, $user, $id);
		} elseif ($project->socid > 0) {
			if ($project->fetch_thirdparty() <= 0 || !checkUserAccessToObject($user, array('societe'), (int) $project->socid, 'societe', '', 'rowid')
				|| !is_object($project->thirdparty) || (int) $project->thirdparty->id !== (int) $project->socid) {
				throw new RuntimeException('LmdbSiteError');
			}
			$source = $project->thirdparty;
		}
		return array('link'=>(int) $row->linkid, 'id'=>$id, 'source'=>$source);
	}

	private static function contact(Project $project, User $user, int $id): Contact
	{
		$c = new Contact($project->db);
		if ($c->fetch($id) <= 0 || !$c->status || ($c->priv && (int) $c->user_creation_id !== (int) $user->id)
			|| !checkUserAccessToObject($user, array('contact'), $id, 'socpeople&societe', '', 'fk_soc')
			|| ($c->socid > 0 && !checkUserAccessToObject($user, array('societe'), (int) $c->socid, 'societe', '', 'rowid'))) {
			throw new RuntimeException('LmdbSiteError');
		}
		return $c;
	}

	public static function save(Project $project, User $user, int $entity, int $expected, int $id): void
	{
		$db = $project->db;
		if (!$db->begin()) throw new RuntimeException('LmdbSiteError');
		try {
			$state = self::read($project, $user, $entity, true);
			if ($expected !== $state['link']) throw new RuntimeException('LmdbSiteError');
			if ($state['id'] !== $id) {
				if ($id) self::contact($project, $user, $id);
				if ($expected && $project->delete_contact($expected) <= 0) throw new RuntimeException('LmdbSiteError');
				if ($id && $project->add_contact($id, 'PROJECTADD', 'external') <= 0) throw new RuntimeException('LmdbSiteError');
				if (self::read($project, $user, $entity, true)['id'] !== $id) throw new RuntimeException('LmdbSiteError');
			}
			if (!$db->commit()) throw new RuntimeException('LmdbSiteError');
		} catch (Throwable $e) {
			$db->rollback();
			throw $e;
		}
	}
}
