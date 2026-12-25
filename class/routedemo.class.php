<?php
/** Synthetic scenario, never persisted as business data. */
final class LmdbRouteDemoV1 implements LmdbRouteSourceV1
{
	private $day;
	public function __construct(int $entity, string $date, string $timezone)
	{
		$base = new DateTimeImmutable($date,new DateTimeZone($timezone));
		$day = ['version'=>1,'entity'=>$entity,'timezone'=>$timezone,'date'=>$date,'mode'=>'balanced','weights'=>[40,40,20],
			'depot'=>'Atelier • Angoulême','start'=>'08:00','end'=>'17:00','breaks'=>[['12:00','13:00']],'tolerance'=>0,
			'source'=>'demo','staff'=>[],'jobs'=>[],'matrix'=>[]];
		foreach (['Ana Moreau','Jules Petit','Lina Martin'] as $i=>$name) {
			$day['staff'][] = ['id'=>'T'.$i,'name'=>$name,'free'=>[['08:00','18:00']],'busy'=>$i===2 ? [['10:00','14:00']] : []];
		}
		$examples = [
			['A','Ferme des Ormes','Vars',65,2,-42,'urgent','08:00','10:00','safe',240],
			['B','École des Pins','Champniers',45,1,-6,'due','10:00','11:30','indoor',0],
			['C','Halle du marché','Ruelle',35,1,2,'upcoming','08:00','16:00','risk',95],
			['E','Atelier du Parc','Soyaux',70,2,-5,'due','13:00','17:00','safe',320],
			['F','Résidence Bellevue','Gond-Pontouvre',50,1,4,'upcoming','09:00','17:00','unknown',135],
			['G','Gymnase des Vignes','Fléac',45,1,1,'due','08:00','17:00','blocked',150],
			['H','Moulin de la Vallée','Nersac',null,1,6,'upcoming','08:00','17:00','safe',null],
			['J','Bureaux du Port','Saint-Yrieix',55,1,1,'due','10:00','11:00','indoor',120],
		];
		foreach ($examples as [$id,$name,$place,$duration,$staff,$offset,$status,$a,$b,$weather,$amount]) {
			$job = compact('id','name','place','duration','status','amount');
			$job['due'] = $base->modify($offset.' days')->format('Y-m-d');
			$job['windows'] = [[$a,$b]];
			$job['services'] = [['name'=>$weather==='indoor' ? 'Contrôle en local' : 'Entretien extérieur','staff'=>$staff,'weather'=>$weather]];
			if ($staff===2) $job['services'][] = ['name'=>'Relevé','staff'=>1,'weather'=>'indoor'];
			if ($id==='B') { $job['lock']='10:15'; $job['included']=true; }
			$job['isolated'] = $id==='A';
			$day['jobs'][] = $job;
		}
		$keys = array_merge(['D'],array_column($day['jobs'],'id'));
		foreach ($keys as $i=>$from) foreach ($keys as $k=>$to) {
			if ($from !== $to) $day['matrix'][$from][$to] = ($from==='A' || $to==='A' ? 23 : 7)+($i*7+$k*3)%14;
		}
		$day['alternatives'] = [['id'=>'J','date'=>$base->modify('+1 day')->format('Y-m-d'),'a'=>'09:00','b'=>'11:00','weather'=>'indoor','verified'=>true]];
		$this->day = $day;
	}
	public function day(): array { return $this->day; }
}
