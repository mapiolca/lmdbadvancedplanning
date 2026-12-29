<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

/** Local, north-up map. Keys are visit numbers, zero is the depot. */
final class LmdbRoutePrintMap
{
	/** @param array<int,array{latitude:float,longitude:float}|null> $points
	 * @return array<int,list<array{float,float}>>
	 */
	public static function roads(array $points, $db, $user): array
	{
		$paths = [];
		if (!isModEnabled('lmdbzoning') || !$user->hasRight('lmdbzoning','lmdbzoning','read')
			|| !dol_include_once('/lmdbzoning/class/lmdbzoningtravelservice.class.php')
			|| !method_exists('LmdbZoningTravelService','cachedPath')) return [];
		$travel = new LmdbZoningTravelService($db);
		$points[] = $points[0];
		foreach ($points as $i=>$end) {
			if (!$end || !$i || !$points[$i-1]) continue;
			try {
				$path = $travel->cachedPath($points[$i-1],$end,$user);
				if (!$path) continue;
				// Bound the number of vertices embedded in the PDF.
				$step = max(1,(int) ceil(count($path)/400));
				for ($j=0; $j<count($path)-1; $j+=$step) $paths[$i][] = $path[$j];
				$paths[$i][] = $path[count($path)-1];
			} catch (Throwable $e) {
				dol_syslog('LMDB route geometry unavailable',LOG_WARNING);
			}
		}
		return $paths;
	}

	/** @param array<int,array{latitude:float,longitude:float}|null> $points
	 * @param array<int,list<array{float,float}>> $paths
	 * @return array{float,float,float,float} Centre, longitude correction and millimetres per latitude degree.
	 */
	public static function bounds(array $points, array $paths): array
	{
		$x = array_column(array_filter($points),'longitude');
		$y = array_column(array_filter($points),'latitude');
		foreach ($paths as $path) foreach ($path as [$lon,$lat]) {
			$x[] = $lon;
			$y[] = $lat;
		}
		$lat = (max($y)+min($y))/2;
		$ratio = max(0.01,cos(deg2rad($lat)));
		$scale = min(85/max(0.02,(max($x)-min($x))*$ratio),49/max(0.02,max($y)-min($y)));
		return [(max($x)+min($x))/2,$lat,$ratio,$scale];
	}

	/** @param array<int,array{latitude:float,longitude:float}|null> $points
	 * @param array<int,list<array{float,float}>> $paths
	 */
	public static function draw($pdf, string $font, float $top, array $points, array $paths): void
	{
		[$cx,$cy,$ratio,$scale] = self::bounds($points,$paths);
		$px = static fn($x)=>65+($x-$cx)*$ratio*$scale;
		$py = static fn($y)=>$top+33-($y-$cy)*$scale;
		$pdf->StartTransform();
		$pdf->Rect(14,$top,102,66,'CNZ');
		$pdf->Rect(14,$top,102,66,'F',[],[238,245,248]);
		$pdf->SetFont($font,'',8);
		$pdf->SetTextColor(95,117,129);
		$land = __DIR__.'/../img/departements.json';
		foreach (is_readable($land) ? (json_decode((string) file_get_contents($land),true) ?: []) : [] as [$code,$bbox,$ring]) {
			[$w,$s,$e,$n] = $bbox;
			if ($px($w)>116 || $px($e)<14 || $py($s)<$top || $py($n)>$top+66) continue;
			$poly = [];
			foreach ($ring as [$x,$y]) {
				$poly[] = $px($x);
				$poly[] = $py($y);
			}
			$pdf->Polygon($poly,'DF',['all'=>['width'=>0.18,'color'=>[179,198,193]]],[246,248,241]);
			if (($e-$w)*$ratio*$scale>13 && ($n-$s)*$scale>10) {
				$x = $px(($w+$e)/2);
				$y = $py(($s+$n)/2);
				if ($x>18 && $x<111 && $y>$top+4 && $y<$top+60) $pdf->Text($x-2,$y,$code);
			}
		}
		$pdf->Text(16,$top+1,'N ↑');
		$km = 10 ** floor(log10(27*111.2/$scale));
		foreach ([5,2] as $factor) if ($km*$factor*$scale/111.2<=27) {
			$km *= $factor;
			break;
		}
		$pdf->Line(17,$top+63,17+$km*$scale/111.2,$top+63,['width'=>0.5,'color'=>[71,90,104]]);
		$pdf->Text(16,$top+58,$km.' km');
		$points[] = $points[0];
		foreach ($points as $i=>$p) {
			if (!$p || !$i || !$points[$i-1]) continue;
			$a = $points[$i-1];
			$line = [];
			foreach ($paths[$i] ?? [[$a['longitude'],$a['latitude']],[$p['longitude'],$p['latitude']]] as [$x,$y]) {
				$line[] = $px($x);
				$line[] = $py($y);
			}
			$pdf->PolyLine($line,'D',['all'=>['width'=>0.65,'color'=>[35,88,135],'dash'=>isset($paths[$i]) ? 0 : '3,3']]);
		}
		array_pop($points);
		$markers = [];
		foreach (array_filter($points) as $i=>$p) {
			$x = $px($p['longitude']);
			$y = $py($p['latitude']);
			// Spread coincident stops and retain a leader to the actual position.
			$a = $x;
			$b = $y;
			for ($j=1; $j<=300; $j++) {
				$overlap = false;
				foreach ($markers as [$mx,$my]) if (hypot($mx-$a,$my-$b)<8) $overlap = true;
				if (!$overlap && $a>=18 && $a<=112 && $b>=$top+4 && $b<=$top+62) break;
				$a = $x+3*sqrt($j)*cos(2.4*$j);
				$b = $y+3*sqrt($j)*sin(2.4*$j);
			}
			$markers[$i] = [$a,$b];
			if ($a!==$x) $pdf->Line($x,$y,$a,$b,['width'=>0.25,'dash'=>0,'color'=>[90,105,117]]);
		}
		foreach ($markers as $i=>[$a,$b]) {
			$pdf->Circle($a,$b,3.5,0,360,'F',[],$i ? [16,104,101] : [44,61,83]);
			$pdf->SetTextColor(255,255,255);
			$pdf->SetFont($font,'B',9);
			$pdf->SetXY($a-3.5,$b-3.5);
			$pdf->Cell(7,7,$i ? (string) $i : 'D',0,0,'C');
		}
		$pdf->StopTransform();
		$pdf->SetTextColor(0,0,0);
		$pdf->SetXY(14,$top+67);
	}
}
