<?php
namespace Drupal\thinkrium_predictor\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\thinkrium_predictor\Math\Regression;
use Drupal\Component\Utility\Html;

final class PredictorForm extends FormBase {
  public function getFormId(): string { return 'thinkrium_predictor_form'; }
  public function buildForm(array $form, FormStateInterface $state): array {
    $types = \Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple();
    $bundles = [];
    foreach ($types as $id => $type) { $bundles[$id] = $type->label(); }
    $bundle = $state->getValue('bundle') ?: array_key_first($bundles);
    $form['bundle'] = ['#type'=>'select','#title'=>$this->t('Content type'),'#options'=>$bundles,'#default_value'=>$bundle,'#ajax'=>['callback'=>'::refresh','wrapper'=>'predictor-fields'],'#limit_validation_errors'=>[]];
    $form['fields'] = ['#type'=>'container','#attributes'=>['id'=>'predictor-fields']];
    $dates = ['created'=>$this->t('Created date')]; $numbers = [];
    if ($bundle && isset($bundles[$bundle])) {
      foreach (\Drupal::service('entity_field.manager')->getFieldDefinitions('node',$bundle) as $id=>$def) {
        if ($def->getFieldStorageDefinition()->getCardinality() !== 1) { continue; }
        if ($def->getType() === 'datetime') { $dates[$id] = $def->getLabel(); }
        if (in_array($def->getType(), ['integer','decimal','float'], TRUE) && $def instanceof \Drupal\field\FieldConfigInterface) { $numbers[$id] = $def->getLabel(); }
      }
    }
    $form['fields']['date'] = ['#type'=>'select','#title'=>$this->t('Date field'),'#options'=>$dates];
    $form['fields']['numeric'] = ['#type'=>'select','#title'=>$this->t('Numeric fields'),'#options'=>$numbers,'#multiple'=>TRUE,'#required'=>TRUE];
    $form['days'] = ['#type'=>'number','#title'=>$this->t('Forecast days'),'#default_value'=>30,'#min'=>1,'#max'=>365,'#required'=>TRUE];
    $form['holdout'] = ['#type'=>'number','#title'=>$this->t('Backtest days'),'#default_value'=>30,'#min'=>1,'#max'=>365,'#required'=>TRUE];
    $form['mode'] = ['#type'=>'select','#title'=>$this->t('Comparison scale'),'#options'=>['raw'=>'Raw values','index'=>'Indexed (first value = 100)'],'#default_value'=>'index'];
    $form['aggregation'] = ['#type'=>'select','#title'=>$this->t('Daily aggregation'),'#options'=>['sum'=>'Sum','mean'=>'Mean'],'#default_value'=>'sum'];
    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = ['#type'=>'submit','#value'=>$this->t('Generate forecast')];
    if ($result = $state->get('forecast')) { $form['result'] = $result; }
    return $form;
  }
  public function refresh(array &$form, FormStateInterface $state): array { return $form['fields']; }
  public function submitForm(array &$form, FormStateInterface $state): void {
    $state->setRebuild(); $state->set('forecast', NULL);
    $bundle=$state->getValue('bundle'); $date=$state->getValue('date');
    $fields=array_values((array)$state->getValue('numeric')); $days=(int)$state->getValue('days'); $hold=(int)$state->getValue('holdout');
    $labels=$form['fields']['numeric']['#options'];
    $fields=array_values(array_intersect($fields,array_keys($labels)));
    if (!$fields || count($fields)>20) { $this->messenger()->addError($this->t('Select 1 to 20 numeric fields.')); return; }
    $storage=\Drupal::entityTypeManager()->getStorage('node');
    $ids=$storage->getQuery()->accessCheck(TRUE)->condition('type',$bundle)->condition('status',1)->range(0,10001)->execute();
    if (count($ids)>10000) { $this->messenger()->addError($this->t('Maximum 10,000 records.')); return; }
    $daily=$counts=[];
    foreach (array_chunk($ids,200) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        if (!$node->access('view') || !$node->hasField($date) || !$node->get($date)->access('view')) continue;
        $d=$node->get($date)->value; if (!$d) continue;
        try { $day=$date==='created' ? gmdate('Y-m-d',(int)$d) : (new \DateTimeImmutable($d,new \DateTimeZone('UTC')))->format('Y-m-d'); } catch (\Exception $e) { continue; }
        foreach ($fields as $f) {
          if (!$node->hasField($f) || !$node->get($f)->access('view')) continue;
          $v=$node->get($f)->value; if (!is_numeric($v)||!is_finite((float)$v)) continue;
          $daily[$f][$day]=($daily[$f][$day]??0)+(float)$v; $counts[$f][$day]=($counts[$f][$day]??0)+1;
        }
      }
      $storage->resetCache($chunk);
    }
    foreach ($daily as $f=>&$values) { ksort($values); if ($state->getValue('aggregation')==='mean') foreach ($values as $d=>&$v) $v/=$counts[$f][$d]; unset($v); } unset($values);
    $dates=[]; foreach ($daily as $values) $dates=array_merge($dates,array_keys($values));
    if (!$dates) { $this->messenger()->addError($this->t('No usable observations.')); return; }
    $start=strtotime(min($dates).' UTC'); $last=strtotime(max($dates).' UTC'); $end=($last-$start)/86400; $cut=$end-$hold;
    $result=['#type'=>'container','note'=>['#plain_text'=>'Independent ordinary least squares models. Missing dates excluded. Backtest uses a common calendar cutoff; final forecasts refit on all observations. Negative forecasts are not clipped.']];
    $fmt=static fn($v)=>$v===NULL?'N/A':number_format($v,4,'.','');
    $rows=[]; $series=[]; $forecasts=[]; $tests=[];
    foreach ($fields as $f) {
      $values=$daily[$f]??[]; $points=[];
      foreach ($values as $d=>$v) $points[]=[(strtotime($d.' UTC')-$start)/86400,$v];
      if (count($points)<3) { $this->messenger()->addWarning($this->t('@field needs three distinct dates.',['@field'=>$labels[$f]])); continue; }
      $model=Regression::fit($points); $fit=Regression::metrics($points,$model);
      $train=array_values(array_filter($points,static fn($p)=>$p[0]<=$cut)); $test=array_values(array_filter($points,static fn($p)=>$p[0]>$cut));
      $metrics=[NULL,NULL,NULL,NULL]; $back=[];
      if (count($train)>=3 && count($test)>0) { $tm=Regression::fit($train); $metrics=Regression::metrics($test,$tm); foreach ($test as [$x,$y]) $back[]=[$x,$tm[0]*$x+$tm[1]]; }
      $rows[]=array_merge([(string)$labels[$f],count($points),$fmt($model[0]),$fmt($fit[0]),count($train),count($test)],array_map($fmt,$metrics));
      $future=[]; for ($i=1;$i<=$days;$i++) { $x=$end+$i; $y=$model[0]*$x+$model[1]; $future[]=[$x,$y]; $forecasts[$i][$f]=$fmt($y); }
      $series[$f]=[$points,$future];
      if ($back) { $testRows=[]; foreach ($test as $i=>[$x,$y]) $testRows[]=[gmdate('Y-m-d',$start+(int)($x*86400)),$fmt($y),$fmt($back[$i][1]),$fmt($y-$back[$i][1])]; $tests[$f]=['#type'=>'details','#title'=>$labels[$f],'chart'=>['#markup'=>Markup::create($this->chart([$f=>[$test,$back]],$labels,$start,FALSE,TRUE))],'table'=>['#type'=>'table','#header'=>['Date','Actual','Predicted','Residual'],'#rows'=>$testRows]]; }
    }
    if (!$series) return;
    $result['metrics']=['#type'=>'table','#header'=>['Field','Observed days','Slope/day','Fit R²','Train days','Test days','Test R²','Test MSE','Test RMSE','Test MAE'],'#rows'=>$rows];
    $result['chart']=['#markup'=>Markup::create($this->chart($series,$labels,$start,$state->getValue('mode')==='index'))];
    $active=array_keys($series); $corr=[];
    foreach ($active as $a) { $r=[(string)$labels[$a]]; foreach ($active as $b) $r[]=$fmt(Regression::correlation($daily[$a],$daily[$b])); $corr[]=$r; }
    $result['correlation']=['#type'=>'details','#title'=>'Pearson correlation (shared observed dates; not causation)','#open'=>TRUE,'table'=>['#type'=>'table','#header'=>array_merge(['Field'],array_map(static fn($f)=>(string)$labels[$f],$active)),'#rows'=>$corr]];
    $futureRows=[]; foreach ($forecasts as $i=>$values) { $r=[gmdate('Y-m-d',$last+$i*86400)]; foreach ($active as $f) $r[]=$values[$f]; $futureRows[]=$r; }
    $result['future']=['#type'=>'table','#header'=>array_merge(['Forecast date'],array_map(static fn($f)=>(string)$labels[$f],$active)),'#rows'=>$futureRows];
    $result['backtest']=['#type'=>'details','#title'=>'Backtest actual versus predicted','#open'=>TRUE]+$tests;
    $state->set('forecast',$result);
  }
  private function chart(array $series,array $labels,int $start,bool $index,bool $backtest=FALSE): string {
    $colors=['#1674b8','#d97706','#15803d','#9333ea','#be123c','#0891b2','#475569']; $all=[]; $legend=''; $i=0;
    foreach ($series as $f=>[$actual,$future]) {
      $base=$actual[0][1]; if ($index && $base==0) { $legend.='<p>'.Html::escape((string)$labels[$f]).': omitted from indexed chart (zero baseline).</p>'; continue; }
      $scale=$index?100/$base:1; $transform=static fn($p)=>[$p[0],$p[1]*$scale];
      $all[$f]=[array_map($transform,$actual),array_map($transform,$future),$colors[$i++%count($colors)]];
    }
    if (!$all) return $legend;
    $xs=$ys=[]; foreach ($all as [$a,$b,$c]) foreach (array_merge($a,$b) as [$x,$y]) { $xs[]=$x; $ys[]=$y; }
    $min=min($ys); $max=max($ys); $left=min($xs); $right=max($xs); $span=max(1e-9,$max-$min); $width=max(1,$right-$left);
    $points=static fn($data)=>implode(' ',array_map(static fn($p)=>sprintf('%.2f,%.2f',75+650*($p[0]-$left)/$width,220-190*($p[1]-$min)/$span),$data));
    $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 750 260" width="100%" role="img" aria-label="Trend comparison"><path d="M75 20 V220 H725" fill="none" stroke="currentColor"/>';
    foreach ($all as $f=>[$a,$b,$c]) { $svg.='<polyline fill="none" stroke="'.$c.'" stroke-width="2" points="'.$points($a).'"/><polyline fill="none" stroke="'.$c.'" stroke-width="2" stroke-dasharray="6 4" points="'.$points($b).'"/>'; $legend.='<span style="color:'.$c.';margin-right:1em">'.Html::escape((string)$labels[$f]).'</span>'; }
    $svg.='<text x="4" y="30" fill="currentColor">'.number_format($max,2).'</text><text x="4" y="220" fill="currentColor">'.number_format($min,2).'</text><text x="75" y="245" fill="currentColor">'.gmdate('Y-m-d',$start+(int)($left*86400)).'</text><text x="625" y="245" fill="currentColor">'.gmdate('Y-m-d',$start+(int)($right*86400)).'</text></svg>';
    return '<p>'.($index?'Indexed (first observation = 100)':'Raw values').'; solid = actual; dashed = '.($backtest?'backtest prediction':'future forecast').'</p>'.$svg.'<p>'.$legend.'</p>';
  }
}
