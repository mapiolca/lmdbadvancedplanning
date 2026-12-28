<?php
final class LmdbRouteDepots
{
	/** @return array<int,string> Zero denotes the current organisation. */
	public static function choices($db, int $entity, $company, bool $settings = false): array
	{
		global $conf;
		if ($entity <= 0 || $entity !== (int) $conf->entity) throw new RuntimeException('entity');
		$res = $db->query('SELECT rowid,label,address,zip,town,fk_country FROM '.MAIN_DB_PREFIX.'establishment WHERE entity='.$entity.' AND status=1 ORDER BY label,rowid');
		if (!$res) throw new RuntimeException('establishment');
		$list = array();
		while ($row = $db->fetch_object($res)) {
			$id = (int) $row->rowid;
			if ($settings || getDolGlobalInt('LMDBADVANCEDPLANNING_DEPOT_'.$id) === 1) {
				$list[$id] = self::location($row,$row->label);
			}
		}
		if (!$list && !$settings) $list[0] = self::location($company,$company->name);
		return $list;
	}

	private static function location($site, string $label): string
	{
		if (trim((string) $site->address) === '' || trim((string) $site->town) === '') return '';
		$value = preg_replace('/\s+/u',' ',trim($label.' — '.$site->address.' '.$site->zip.' '.$site->town.' '.getCountry((int) ($site->fk_country ?? $site->country_id ?? 0),2)));
		return is_string($value) && strlen($value)<=180 && !preg_match('/[<>]/',$value) ? $value : '';
	}
}
