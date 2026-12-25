<?php
/** Entity-local, immutable source for reconciliation. Never a source of time entries. */
final class LmdbPlanningSnapshot
{
	public static function path(int $entity): string
	{
		global $conf;
		if ($entity <= 0 || $entity !== (int)$conf->entity || empty($conf->lmdbadvancedplanning->multidir_output[$entity])) {
			throw new RuntimeException('directory');
		}
		$root = getMultidirOutput((object)['entity'=>$entity], 'lmdbadvancedplanning');
		if (!$root || strpos($root,'error-') === 0 || is_link($root)) throw new RuntimeException('directory');
		$file = $root.'/comparison-'.$entity.'.json';
		if (is_link($file)) throw new RuntimeException('directory');
		return $file;
	}

	/** @return array{entity:int,years:array,links:array} */
	public static function read(int $entity): array
	{
		$file = self::path($entity);
		if (!is_file($file) || !is_readable($file)) throw new RuntimeException('missing');
		$data = json_decode((string)file_get_contents($file),true,20,JSON_THROW_ON_ERROR);
		if (($data['entity'] ?? null) !== $entity || !is_array($data['years'] ?? null) || !is_array($data['links'] ?? null)) {
			throw new RuntimeException('entity');
		}
		return $data;
	}
}
