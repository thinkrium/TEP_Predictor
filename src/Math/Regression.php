<?php
namespace Drupal\thinkrium_predictor\Math;

final class Regression {
  public static function fit(array $points): array {
    $n = count($points);
    if ($n < 2) { throw new \InvalidArgumentException('Insufficient observations'); }
    $mx = array_sum(array_column($points, 0)) / $n;
    $my = array_sum(array_column($points, 1)) / $n;
    $xx = $xy = 0.0;
    foreach ($points as [$x,$y]) { $xx += ($x-$mx)**2; $xy += ($x-$mx)*($y-$my); }
    if ($xx <= 0) { throw new \InvalidArgumentException('No time variation'); }
    $m = $xy/$xx;
    return [$m, $my-$m*$mx];
  }
  public static function metrics(array $points, array $model): array {
    $n=count($points); $mean=array_sum(array_column($points,1))/$n;
    $sse=$sst=$absolute=0.0;
    foreach ($points as [$x,$y]) { $e=$y-($model[0]*$x+$model[1]); $sse+=$e**2; $absolute+=abs($e); $sst+=($y-$mean)**2; }
    return [$sst>0 ? 1-$sse/$sst : NULL, $sse/$n, sqrt($sse/$n), $absolute/$n];
  }
  public static function correlation(array $a,array $b): ?float {
    $a=array_intersect_key($a,$b); $b=array_intersect_key($b,$a); $n=count($a);
    if ($n<3) return NULL;
    $ma=array_sum($a)/$n; $mb=array_sum($b)/$n; $aa=$bb=$ab=0.0;
    foreach ($a as $k=>$v) { $x=$v-$ma; $y=$b[$k]-$mb; $aa+=$x*$x; $bb+=$y*$y; $ab+=$x*$y; }
    return $aa>0 && $bb>0 ? max(-1,min(1,$ab/sqrt($aa*$bb))) : NULL;
  }
}
