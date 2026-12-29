<?php
require_once __DIR__.'/dailyroute.class.php';

interface LmdbRouteSourceV1
{
	/** @return array<string,mixed> */
	public function day(): array;
}

/** Explicit manual values. No business object is fetched from a client-supplied ID. */
final class LmdbManualRouteV1 implements LmdbRouteSourceV1
{
	private $data;
	public function __construct(array $data, int $entity, string $timezone)
	{
		if (($data['entity'] ?? null) !== $entity || ($data['version'] ?? null) !== 1) throw new InvalidArgumentException('entity');
		$data['timezone'] = $timezone;
		$data['source'] = 'manual';
		foreach ($data['jobs'] ?? [] as $job) {
			if (($job['origin'] ?? 'manual') !== 'manual') throw new InvalidArgumentException('origin');
		}
		$this->data = $data;
	}

	public function day(): array
	{
		return $this->data;
	}
}

/** Prepared directed matrix cache. Never persisted outside the caller's session. */
final class LmdbRouteMatrixV1
{
	/** Group identical location inputs before applying the Zoning point limit.
	 * @param list<array<string,mixed>> $jobs
	 * @return list<array<string,array{job:array<string,mixed>,ids:list<string>}>>
	 */
	public static function batches(array $jobs): array
	{
		$groups = [];
		foreach ($jobs as $job) {
			$key = serialize([$job['projectId'] ?? null, $job['place'] ?? null, $job['latitude'] ?? null, $job['longitude'] ?? null]);
			$groups[$key] ??= ['job'=>$job, 'ids'=>[]];
			$groups[$key]['ids'][] = $job['id'];
		}
		return array_chunk($groups, 11, true);
	}

	/** Use the provider's diagonal too: an unresolved site has a null self-trip.
	 * @param array<string,array{job:array<string,mixed>,ids:list<string>}> $groups
	 * @param array<string,array<string,int|null>> $matrix
	 * @return array<string,array<string,int|null>>
	 */
	public static function expand(array $groups, array $matrix): array
	{
		$representatives = ['D'=>'D'];
		foreach ($groups as $group) {
			foreach ($group['ids'] as $id) $representatives[$id] = $group['job']['id'];
		}
		$result = [];
		foreach ($representatives as $from=>$a) {
			foreach ($representatives as $to=>$b) $result[$from][$to] = $matrix[$a][$b] ?? null;
		}
		return $result;
	}

	/** Only saved, authorized visits are sent to the configured router.
	 * @param array<string,mixed> $day
	 * @return array<string,array<string,float|string>>
	 */
	public static function locations(array $day, LmdbSiteWeather $sites): array
	{
		$address = explode(' — ', $day['depot'], 2)[1] ?? '';
		if (!isset($day['depotId']) || $address === '' || !count($day['jobs']) || count($day['jobs']) > 11) {
			throw new InvalidArgumentException('roadScope');
		}
		$points = ['D'=>['address'=>$address]];
		foreach ($day['jobs'] as $job) {
			$points[$job['id']] = $sites->mapPoint($job) ?? [];
		}
		return $points;
	}

	public static function prepare(array $day, array &$cache, int $now): array
	{
		$key = hash('sha256',serialize([$day['entity'],$day['source'],$day['date'],$day['depot'],array_column($day['jobs'],'place','id'),$day['matrix']]));
		if (($cache['key'] ?? '') !== $key || $now < $cache['at'] || $now-$cache['at'] >= 3600) {
			$cache = ['key'=>$key,'at'=>$now,'source'=>$day['source'],'matrix'=>$day['matrix']];
		}
		$day['matrix'] = $cache['matrix'];
		return $day;
	}
}

/** Known subsequent dates only. A suggestion never schedules or moves anything. */
final class LmdbRouteReportsV1
{
	public static function suggest(array $day, array $future, array $ids, ?LmdbSiteWeather $weather = null): array
	{
		$reports = [];
		$start = new DateTimeImmutable($day['date'],new DateTimeZone($day['timezone']));
		$last = $start->modify('sunday this week')->format('Y-m-d');
		ksort($future);
		foreach ($future as $date=>$slots) {
			if ($date <= $day['date'] || $date > $last) continue;
			foreach ($day['jobs'] as $job) {
				$id = $job['id'];
				if (!in_array($id,$ids,true) || isset($reports[$id]) || isset($job['lock']) || !isset($slots['windows'][$id])) continue;
				$next = $day;
				$next['date'] = $date;
				$next['staff'] = $slots['staff'] ?? [];
				$job['windows'] = $slots['windows'][$id];
				$job['services'] = $job['services'] ?? [];
				foreach ($job['services'] as $index=>$service) {
					if (in_array($service['weather'] ?? '', ['indoor','forecast'],true)) continue;
					$condition = $slots['weather'][$id][$index] ?? 'unknown';
					$job['services'][$index]['weather'] = $condition === 'indoor' ? 'unknown' : $condition;
				}
				$next['jobs'] = [$job];
				new LmdbDailyRoute($next,$day['entity']);
				$r = (new LmdbDailyRoute($next,$day['entity'],6000,$weather ? $weather->prepare($next) : []))->simulate([$id]);
				if (!isset($r['error']) && !$r['unknown']) $reports[$id] = ['date'=>$date,'at'=>$r['stops'][0]['begin'],'return'=>$r['return'],'team'=>$r['team']];
			}
		}
		return $reports;
	}
}
